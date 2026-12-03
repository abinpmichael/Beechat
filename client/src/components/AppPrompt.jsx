import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Smartphone, X, Share, BellRing } from 'lucide-react';
import {
  getInstallPrompt, onInstallPromptChange, promptInstall, isStandalone, isIOS,
  pushSupported, pushPermission, enablePush, syncPush, getPushSubscription,
} from '../utils/pwa';

const DISMISS_KEY = 'bee_app_prompt_dismissed';

// The bar at the top of the dashboard for every logged-in user:
//  1. "Install the BeeChat app" (one tap on Android/Chrome/Edge; Share > Add to
//     Home Screen steps on iPhone/iPad, which iPhone needs for notifications);
//  2. "Turn on notifications" for new chats and ticket replies on this device.
// Hidden once both are done, or after the user closes it (Settings > Mobile App
// & Alerts still has the controls).
export default function AppPrompt() {
  const [installEvt, setInstallEvt] = useState(getInstallPrompt());
  const [pushOn, setPushOn] = useState(null); // null = checking
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [dismissed, setDismissed] = useState(() => localStorage.getItem(DISMISS_KEY) === '1');

  useEffect(() => onInstallPromptChange(setInstallEvt), []);

  useEffect(() => {
    let live = true;
    (async () => {
      try {
        const sub = await getPushSubscription();
        if (sub && pushPermission() === 'granted') { syncPush().catch(() => {}); if (live) setPushOn(true); }
        else if (live) setPushOn(false);
      } catch { if (live) setPushOn(false); }
    })();
    return () => { live = false; };
  }, []);

  if (dismissed || pushOn === null) return null;

  const standalone = isStandalone();
  const ios = isIOS();
  const showInstall = !standalone && (installEvt || ios);
  const canPush = pushSupported() && pushPermission() !== 'denied' && !pushOn;
  if (!showInstall && !canPush) return null;

  const dismiss = () => { localStorage.setItem(DISMISS_KEY, '1'); setDismissed(true); };

  const turnOn = async () => {
    setBusy(true); setError('');
    try { await enablePush(); setPushOn(true); }
    catch (e) { setError(e?.response?.data?.error || e.message || 'Could not turn on notifications.'); }
    finally { setBusy(false); }
  };

  let text;
  if (showInstall && ios && !pushSupported()) {
    text = <>Reply to chats from your phone: tap <Share className="inline w-4 h-4 -mt-1" /> <b>Share</b>, then <b>Add to Home Screen</b>. Open BeeChat from there to get notifications.</>;
  } else if (showInstall) {
    text = <>Install the BeeChat app to answer chats and tickets from this device.</>;
  } else {
    text = <>Get a notification on this device for new chats and ticket replies.</>;
  }

  return (
    <div className="mx-4 md:mx-10 mt-3 md:mt-4 rounded-2xl border-2 border-amber-100 bg-amber-50 px-4 py-3 text-slate-800">
      <div className="flex items-start sm:items-center gap-3">
        {showInstall ? <Smartphone className="w-5 h-5 text-amber-500 shrink-0" /> : <BellRing className="w-5 h-5 text-amber-500 shrink-0" />}
        <p className="flex-1 text-xs md:text-sm font-bold">{text}</p>
        <button onClick={dismiss} aria-label="Hide" className="p-1 text-slate-400 hover:text-slate-700 shrink-0"><X className="w-4 h-4" /></button>
      </div>
      <div className="flex flex-wrap items-center gap-2 mt-2 sm:ml-8">
        {showInstall && installEvt && (
          <button onClick={() => promptInstall()}
            className="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-[10px] font-black uppercase tracking-widest">
            Install app
          </button>
        )}
        {canPush && (
          <button onClick={turnOn} disabled={busy}
            className="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-700 text-white text-[10px] font-black uppercase tracking-widest disabled:opacity-50">
            {busy ? 'Turning on…' : 'Turn on notifications'}
          </button>
        )}
        <Link to="/dashboard/settings?tab=app" className="text-[10px] font-black uppercase tracking-widest text-slate-400 hover:text-slate-700">Settings</Link>
      </div>
      {error && <p className="mt-2 sm:ml-8 text-xs font-bold text-rose-600">{error}</p>}
    </div>
  );
}
