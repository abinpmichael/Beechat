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

  if (!('serviceWorker' in navigator) || !isAppPath(window.location.pathname)) return;
  // Not in `vite dev`: hot reload and a service worker don't mix.
  if (import.meta.env.DEV) return;
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
  });
}
