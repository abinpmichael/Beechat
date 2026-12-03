import { useEffect, useState } from 'react';
import { Smartphone, X, Share } from 'lucide-react';
import { getInstallPrompt, onInstallPromptChange, promptInstall, isStandalone, isIOS } from '../utils/pwa';

const DISMISS_KEY = 'bee_install_hint_dismissed';

// A small "Install app" bar for admins. Android / desktop Chrome / Edge get a
// one-tap Install button; iPhone/iPad get the Share > Add to Home Screen steps.
export default function InstallAppHint() {
  const [prompt, setPrompt] = useState(getInstallPrompt());
  const [dismissed, setDismissed] = useState(() => localStorage.getItem(DISMISS_KEY) === '1');

  useEffect(() => onInstallPromptChange(setPrompt), []);

  if (dismissed || isStandalone()) return null;
  const ios = isIOS();
  if (!prompt && !ios) return null;

  const dismiss = () => {
    localStorage.setItem(DISMISS_KEY, '1');
    setDismissed(true);
  };

  return (
    <div className="mx-6 md:mx-10 mt-4 flex items-center gap-3 rounded-2xl border-2 border-amber-100 bg-amber-50 px-4 py-3 text-slate-800">
      <Smartphone className="w-5 h-5 text-amber-500 shrink-0" />
      <p className="flex-1 text-xs md:text-sm font-bold">
        {ios ? (
          <>Get BeeChat as an app: tap <Share className="inline w-4 h-4 -mt-1" /> <span className="font-black">Share</span>, then <span className="font-black">Add to Home Screen</span>.</>
        ) : (
          <>Install BeeChat Admin as an app on this device.</>
        )}
      </p>
      {!ios && (
        <button
          onClick={() => promptInstall()}
          className="px-4 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white text-[10px] font-black uppercase tracking-widest"
        >
          Install app
        </button>
      )}
      <button onClick={dismiss} aria-label="Hide install hint" className="p-1 text-slate-400 hover:text-slate-700">
        <X className="w-4 h-4" />
      </button>
    </div>
  );
}
