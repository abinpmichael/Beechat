import axios from 'axios';
import { API_BASE_URL } from '../config';

// Registers the app service worker on the dashboard/login screens only.
// Not inside iframes (the chat widget runs in one on customers' sites) and not
// on the public pages, so the marketing site and widget behave exactly as before.

let deferredPrompt = null;
const listeners = new Set();

export const isStandalone = () =>
  window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;

export const isIOS = () =>
  /iphone|ipad|ipod/i.test(navigator.userAgent) ||
  (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

export const getInstallPrompt = () => deferredPrompt;

export const onInstallPromptChange = (fn) => {
  listeners.add(fn);
  return () => listeners.delete(fn);
};

const notify = () => listeners.forEach((fn) => fn(deferredPrompt));

export const promptInstall = async () => {
  if (!deferredPrompt) return null;
  deferredPrompt.prompt();
  const { outcome } = await deferredPrompt.userChoice;
  deferredPrompt = null;
  notify();
  return outcome;
};

const isAppPath = (p) =>
  p === '/dashboard' || p.startsWith('/dashboard/') || p === '/login' || p === '/register';

export function setupPwa() {
  if (typeof window === 'undefined') return;
  let inIframe;
  try { inIframe = window.self !== window.top; } catch { inIframe = true; }
  if (inIframe) return;

  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferredPrompt = e;
    notify();
  });
  window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    notify();
  });

  if ('serviceWorker' in navigator) {
    // A tapped notification asks the open app to show a chat or ticket
    navigator.serviceWorker.addEventListener('message', (e) => {
      if (e.data?.type === 'open-url' && typeof e.data.url === 'string' && e.data.url.startsWith('/')) {
        window.history.pushState({}, '', e.data.url);
        window.dispatchEvent(new PopStateEvent('popstate'));
      }
    });
  }

  if (!('serviceWorker' in navigator) || !isAppPath(window.location.pathname)) return;
  // Not in `vite dev`: hot reload and a service worker don't mix.
  if (import.meta.env.DEV) return;
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
  });
}

/* ─── Push notifications ─────────────────────────────────────────────────
 * Web Push today (Chrome/Edge/Firefox, Android, and iPhone/iPad 16.4+ once the
 * app is on the Home Screen). Everything goes through these few functions so a
 * native store app (Capacitor) can later swap in its own push plugin here.
 */

const PUSH_API = `${API_BASE_URL}/push.php`;
const authHeaders = () => ({ Authorization: `Bearer ${localStorage.getItem('token')}` });

export const pushSupported = () =>
  'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

export const pushPermission = () => ('Notification' in window ? Notification.permission : 'unsupported');

const keyToBytes = (b64) => {
  const pad = '='.repeat((4 - (b64.length % 4)) % 4);
  const raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
  return Uint8Array.from(raw, (c) => c.charCodeAt(0));
};

const readyRegistration = async () => {
  // The worker is normally registered at page load; make sure it is, then wait for it.
  if (!(await navigator.serviceWorker.getRegistration('/'))) {
    await navigator.serviceWorker.register('/sw.js', { scope: '/' });
  }
  return navigator.serviceWorker.ready;
};

export async function getPushSubscription() {
  if (!pushSupported()) return null;
  const reg = await navigator.serviceWorker.getRegistration('/');
  return reg ? reg.pushManager.getSubscription() : null;
}

/** Ask permission (must be called from a tap) and register this device. */
export async function enablePush(prefs = {}) {
  if (!pushSupported()) throw new Error('This browser cannot show notifications. On iPhone, add BeeChat to your Home Screen first.');
  const perm = await Notification.requestPermission();
  if (perm !== 'granted') throw new Error(perm === 'denied'
    ? 'Notifications are blocked for this site. Allow them in your browser or phone settings, then try again.'
    : 'Notifications were not allowed.');
  const reg = await readyRegistration();
  const { data } = await axios.get(`${PUSH_API}?action=public_key`, { headers: authHeaders() });
  let sub = await reg.pushManager.getSubscription();
  if (sub) {
    // A subscription made with another key cannot be reused
    const current = sub.options?.applicationServerKey;
    const want = keyToBytes(data.publicKey);
    if (current && new Uint8Array(current).toString() !== want.toString()) { await sub.unsubscribe(); sub = null; }
  }
  if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyToBytes(data.publicKey) });
  const res = await axios.post(PUSH_API, { action: 'subscribe', subscription: sub.toJSON(), ...prefs }, { headers: authHeaders() });
  return res.data;
}

/** Re-send this device's subscription for the logged-in user (cheap; keeps the server list right). */
export async function syncPush() {
  if (pushPermission() !== 'granted') return null;
  const sub = await getPushSubscription();
  if (!sub) return null;
  const res = await axios.post(PUSH_API, { action: 'subscribe', subscription: sub.toJSON() }, { headers: authHeaders() });
  return res.data;
}

export async function pushStatus() {
  const sub = await getPushSubscription();
  if (!sub) return { subscribed: false, notify_chats: true, notify_tickets: true };
  const { data } = await axios.get(`${PUSH_API}?action=status&endpoint=${encodeURIComponent(sub.endpoint)}`, { headers: authHeaders() });
  return data;
}

export async function setPushPrefs(prefs) {
  const sub = await getPushSubscription();
  if (!sub) return;
  await axios.post(PUSH_API, { action: 'prefs', endpoint: sub.endpoint, ...prefs }, { headers: authHeaders() });
}

export async function sendTestPush() {
  const sub = await getPushSubscription();
  const { data } = await axios.post(PUSH_API, { action: 'test', endpoint: sub?.endpoint }, { headers: authHeaders() });
  return data;
}

/** Stop notifications on this device (also used on log out, so a shared phone stops getting them). */
export async function disablePush({ keepBrowserSubscription = false } = {}) {
  const headers = authHeaders(); // read now: on log out the token is removed right after this call
  const sub = await getPushSubscription().catch(() => null);
  if (!sub) return;
  try {
    await axios.post(PUSH_API, { action: 'unsubscribe', endpoint: sub.endpoint }, { headers });
  } catch { /* offline or already logged out */ }
  if (!keepBrowserSubscription) await sub.unsubscribe().catch(() => {});
}
