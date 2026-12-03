import { useEffect, useState } from 'react';
import { BellRing, Smartphone, Share, Check } from 'lucide-react';
import {
  isStandalone, isIOS, getInstallPrompt, onInstallPromptChange, promptInstall,
  pushSupported, pushPermission, enablePush, disablePush, pushStatus, setPushPrefs, sendTestPush,
} from '../utils/pwa';

function Toggle({ on, onClick, label, hint, busy }) {
  return (
    <button type="button" onClick={onClick} disabled={busy}
      className="w-full flex items-center justify-between gap-4 p-4 rounded-2xl bg-white border border-slate-100 text-left disabled:opacity-60">
      <span>
        <span className="block text-sm font-black text-slate-900">{label}</span>
        <span className="block text-xs font-medium text-slate-500">{hint}</span>
      </span>
      <span className={`w-12 h-7 rounded-full p-1 transition-all shrink-0 ${on ? 'bg-indigo-600' : 'bg-slate-200'}`}>
        <span className={`block w-5 h-5 rounded-full bg-white shadow transition-all ${on ? 'translate-x-5' : ''}`} />
      </span>
    </button>
  );
}

// Settings > Mobile App & Alerts: install the app, and choose which
// notifications this device gets. Each device (phone, laptop) is set on its own.
export default function AppNotificationsPanel() {
  const [installEvt, setInstallEvt] = useState(getInstallPrompt());
  const [state, setState] = useState({ loading: true, subscribed: false, notify_chats: true, notify_tickets: true });
  const [msg, setMsg] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => onInstallPromptChange(setInstallEvt), []);
  useEffect(() => {
    pushStatus().then((s) => setState({ loading: false, ...s }))
      .catch(() => setState((p) => ({ ...p, loading: false })));
  }, []);

  const run = async (fn) => {
    setBusy(true); setMsg('');
    try { await fn(); } catch (e) { setMsg(e?.response?.data?.error || e.message || 'Something went wrong.'); }
    finally { setBusy(false); }
  };

  const turnOn = () => run(async () => {
    const r = await enablePush({ notify_chats: state.notify_chats, notify_tickets: state.notify_tickets });
    setState((p) => ({ ...p, subscribed: true, notify_chats: r.notify_chats ?? p.notify_chats, notify_tickets: r.notify_tickets ?? p.notify_tickets }));
    setMsg('Notifications are on for this device.');
  });
  const turnOff = () => run(async () => { await disablePush(); setState((p) => ({ ...p, subscribed: false })); setMsg('Notifications are off for this device.'); });
  const toggle = (key) => run(async () => {
    const next = { notify_chats: state.notify_chats, notify_tickets: state.notify_tickets, [key]: !state[key] };
    if (state.subscribed) await setPushPrefs(next);
    setState((p) => ({ ...p, ...next }));
  });
  const test = () => run(async () => {
    const r = await sendTestPush();
    setMsg(r.success ? 'Test sent. It should appear in a few seconds.' : (r.error || 'The test could not be delivered.'));
  });

  const supported = pushSupported();
  const perm = pushPermission();
  const standalone = isStandalone();
  const ios = isIOS();


  return (
    <div className="space-y-8">
      <section className="space-y-3">
        <h4 className="text-sm font-black text-slate-900 flex items-center gap-2"><Smartphone className="w-4 h-4 text-indigo-600" /> BeeChat app</h4>
        {standalone ? (
          <p className="text-sm text-slate-600 font-medium flex items-center gap-2"><Check className="w-4 h-4 text-emerald-500" /> You are using the installed app.</p>
        ) : installEvt ? (
          <div className="flex flex-wrap items-center gap-3">
            <p className="text-sm text-slate-600 font-medium">Install BeeChat on this device to open it like any other app.</p>
            <button onClick={() => promptInstall()} className="px-5 py-2.5 rounded-xl bg-amber-500 text-white text-xs font-black uppercase tracking-widest">Install app</button>
          </div>
        ) : ios ? (
          <p className="text-sm text-slate-600 font-medium">On iPhone or iPad: open this page in Safari, tap <Share className="inline w-4 h-4 -mt-1" /> <b>Share</b>, then <b>Add to Home Screen</b>. Notifications on iPhone work from the Home Screen app (iOS 16.4 or newer).</p>
        ) : (
          <p className="text-sm text-slate-600 font-medium">On Android, open this page in Chrome and choose <b>Install app</b> (or <b>Add to Home screen</b>) from the ⋮ menu. On a computer, use the install icon in Chrome or Edge's address bar.</p>
        )}
      </section>

      <section className="space-y-3">
        <h4 className="text-sm font-black text-slate-900 flex items-center gap-2"><BellRing className="w-4 h-4 text-indigo-600" /> Notifications on this device</h4>
        {!supported ? (
          <p className="text-sm text-slate-600 font-medium">{ios ? 'Add BeeChat to your Home Screen first (see above), open it from there, then come back here.' : 'This browser cannot show notifications.'}</p>
        ) : perm === 'denied' ? (
          <p className="text-sm text-slate-600 font-medium">Notifications are blocked for BeeChat on this device. Allow them in your browser's site settings (or the phone's Settings → Notifications), then reload this page.</p>
        ) : state.loading ? (
          <p className="text-sm text-slate-400 font-medium">Checking…</p>
        ) : (
          <>
            <Toggle on={state.notify_chats} onClick={() => toggle('notify_chats')} busy={busy} label="Live chats" hint="A visitor asks for an agent, or writes in a chat you handle." />
            <Toggle on={state.notify_tickets} onClick={() => toggle('notify_tickets')} busy={busy} label="Tickets" hint="New tickets and customer replies." />
            <div className="flex flex-wrap gap-3 pt-2">
              {state.subscribed ? (
                <>
                  <button onClick={test} disabled={busy} className="px-5 py-2.5 rounded-xl bg-indigo-600 text-white text-xs font-black uppercase tracking-widest disabled:opacity-50">Send a test</button>
                  <button onClick={turnOff} disabled={busy} className="px-5 py-2.5 rounded-xl bg-slate-100 text-slate-700 text-xs font-black uppercase tracking-widest disabled:opacity-50">Turn off on this device</button>
                </>
              ) : (
                <button onClick={turnOn} disabled={busy} className="px-5 py-2.5 rounded-xl bg-indigo-600 text-white text-xs font-black uppercase tracking-widest disabled:opacity-50">Turn on notifications</button>
              )}
            </div>
          </>
        )}
        {msg && <p className="text-sm font-bold text-slate-700">{msg}</p>}
      </section>
    </div>
  );
}
