import { useState, useEffect } from 'react';
import axios from 'axios';
import { RefreshCw, RotateCcw, Eye, X, Loader2, AlertTriangle, CheckCircle, Clock } from 'lucide-react';
import { API_BASE_URL } from '../config';

const API = `${API_BASE_URL}/super_email_log.php`;
const authHeaders = () => ({ Authorization: `Bearer ${localStorage.getItem('token')}` });

const FILTERS = [
  { id: 'failed', name: 'Failed' },
  { id: 'pending', name: 'Waiting' },
  { id: 'sent', name: 'Sent' },
  { id: 'all', name: 'All' },
];

const STATUS_STYLE = {
  failed: 'bg-rose-50 text-rose-600',
  pending: 'bg-amber-50 text-amber-600',
  sent: 'bg-emerald-50 text-emerald-600',
};

// Plain-language hint for the most common errors.
const hintFor = (err = '') => {
  if (/SMTP not configured/i.test(err)) return 'No email server is set up. Add SMTP details under Gateway & Settings, then retry.';
  if (/authenticat/i.test(err)) return 'The email server rejected the username or password. Check the SMTP login in Gateway & Settings.';
  if (/connect|timed? ?out/i.test(err)) return 'Could not reach the email server. Check the SMTP host and port.';
  if (/recipient|address|mailbox/i.test(err)) return 'The recipient address looks wrong or does not exist.';
  return '';
};

const fmt = (d) => (d ? new Date(d.replace(' ', 'T')).toLocaleString() : '—');

export default function EmailLog({ onCountsChange }) {
  const [filter, setFilter] = useState('failed');
  const [emails, setEmails] = useState([]);
  const [counts, setCounts] = useState({ pending: 0, sent: 0, failed: 0 });
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [viewing, setViewing] = useState(null);

  // Callers set loading=true first (keeps setState out of the effect body).
  const load = async (status = filter) => {
    try {
      const res = await axios.get(`${API}?status=${status}&limit=200`, { headers: authHeaders() });
      setError('');
      setEmails(Array.isArray(res.data?.emails) ? res.data.emails : []);
      const c = res.data?.counts || { pending: 0, sent: 0, failed: 0 };
      setCounts(c);
      onCountsChange && onCountsChange(c);
    } catch (err) {
      setError(err.response?.data?.error || 'Could not load the email log.');
    } finally {
      setLoading(false);
    }
  };

  // Fetch when the filter changes (state is only set after the request returns).
  useEffect(() => { load(filter); }, [filter]); // eslint-disable-line react-hooks/exhaustive-deps, react-hooks/set-state-in-effect

  useEffect(() => {
    if (!viewing) return;
    const onKey = (ev) => { if (ev.key === 'Escape') setViewing(null); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [viewing]);

  const retry = async (id) => {
    setBusy(id ?? 'all');
    setNotice('');
    try {
      const res = await axios.post(API, id ? { action: 'retry', id } : { action: 'retry_all' }, { headers: authHeaders() });
      const n = res.data?.retried || 0;
      setNotice(n ? `${n} email${n === 1 ? '' : 's'} put back in the queue. They go out on the next worker run.` : 'Nothing to retry.');
      await load(filter);
    } catch (err) {
      setError(err.response?.data?.error || 'Retry failed.');
    } finally {
      setBusy(null);
    }
  };

  const viewBody = async (row) => {
    setViewing({ ...row, body: null });
    try {
      const res = await axios.get(`${API}?action=body&id=${row.id}`, { headers: authHeaders() });
      setViewing({ ...row, body: res.data?.body || '' });
    } catch {
      setViewing({ ...row, body: '<p>Could not load this email.</p>' });
    }
  };

  return (
    <div className="space-y-6 animate-in fade-in slide-in-from-bottom-4">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h3 className="text-2xl font-black text-slate-900">Email Log</h3>
          <p className="text-sm text-slate-500 font-medium">Every email the system tried to send, and why any failed.</p>
        </div>
        <div className="flex gap-2">
          <button onClick={() => { setLoading(true); load(filter); }}className="px-4 py-3 bg-white text-slate-600 rounded-2xl font-black text-xs uppercase tracking-widest shadow flex items-center gap-2 hover:text-amber-600">
            <RefreshCw className={`w-4 h-4 ${loading ? 'animate-spin' : ''}`} /> Refresh
          </button>
          <button
            onClick={() => retry(null)} disabled={!counts.failed || busy !== null}
            className="px-4 py-3 bg-slate-900 text-white rounded-2xl font-black text-xs uppercase tracking-widest shadow flex items-center gap-2 hover:bg-amber-500 disabled:opacity-40 disabled:hover:bg-slate-900"
          >
            {busy === 'all' ? <Loader2 className="w-4 h-4 animate-spin" /> : <RotateCcw className="w-4 h-4" />} Retry all failed ({counts.failed})
          </button>
        </div>
      </div>

      <div className="grid grid-cols-3 gap-4">
        <div className="glass p-5 rounded-[2rem] border border-white shadow">
          <div className="flex items-center gap-2 text-rose-600"><AlertTriangle className="w-4 h-4" /><span className="text-[10px] font-black uppercase tracking-widest">Failed</span></div>
          <p className="text-3xl font-black text-slate-900 mt-1">{counts.failed}</p>
        </div>
        <div className="glass p-5 rounded-[2rem] border border-white shadow">
          <div className="flex items-center gap-2 text-amber-600"><Clock className="w-4 h-4" /><span className="text-[10px] font-black uppercase tracking-widest">Waiting</span></div>
          <p className="text-3xl font-black text-slate-900 mt-1">{counts.pending}</p>
        </div>
        <div className="glass p-5 rounded-[2rem] border border-white shadow">
          <div className="flex items-center gap-2 text-emerald-600"><CheckCircle className="w-4 h-4" /><span className="text-[10px] font-black uppercase tracking-widest">Sent</span></div>
          <p className="text-3xl font-black text-slate-900 mt-1">{counts.sent}</p>
        </div>
      </div>

      <div className="flex flex-wrap gap-2 p-2 bg-slate-100 rounded-[2rem] w-fit">
        {FILTERS.map(f => (
          <button key={f.id} onClick={() => { if (f.id !== filter) { setLoading(true); setFilter(f.id); } }}
            className={`px-5 py-2 rounded-2xl font-black text-xs uppercase tracking-widest transition-all ${filter === f.id ? 'bg-amber-500 text-white shadow-lg' : 'bg-white text-slate-400 hover:text-amber-600'}`}>
            {f.name}
          </button>
        ))}
      </div>

      {error && <div className="p-4 bg-rose-50 text-rose-700 rounded-2xl text-sm font-bold">{error}</div>}
      {notice && <div className="p-4 bg-emerald-50 text-emerald-700 rounded-2xl text-sm font-bold">{notice}</div>}

      <div className="glass rounded-[2.5rem] border border-white shadow-xl overflow-x-auto">
        {loading ? (
          <div className="p-12 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-amber-500" /></div>
        ) : emails.length === 0 ? (
          <p className="p-12 text-center text-slate-400 font-bold">{filter === 'failed' ? 'No failed emails. 🎉' : 'No emails here.'}</p>
        ) : (
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="text-[10px] uppercase tracking-widest text-slate-400 border-b border-slate-100">
                <th className="p-4">To</th>
                <th className="p-4">Subject</th>
                <th className="p-4">Status</th>
                <th className="p-4">Why it failed</th>
                <th className="p-4">Tries</th>
                <th className="p-4">Queued</th>
                <th className="p-4">Sent</th>
                <th className="p-4"></th>
              </tr>
            </thead>
            <tbody>
              {emails.map(e => (
                <tr key={e.id} className="border-b border-slate-50 align-top">
                  <td className="p-4 font-bold text-slate-900 min-w-[12rem] break-words">{e.recipient}</td>
                  <td className="p-4 text-slate-700">{e.subject}</td>
                  <td className="p-4"><span className={`px-2 py-1 rounded-lg text-[10px] font-black uppercase tracking-widest ${STATUS_STYLE[e.status] || 'bg-slate-50 text-slate-500'}`}>{e.status === 'pending' ? 'waiting' : e.status}</span></td>
                  <td className="p-4 max-w-xs">
                    {e.error_log ? (
                      <>
                        <p className="text-rose-700 text-xs font-mono break-words">{e.error_log}</p>
                        {hintFor(e.error_log) && <p className="text-slate-500 text-xs mt-1">{hintFor(e.error_log)}</p>}
                      </>
                    ) : <span className="text-slate-300">—</span>}
                  </td>
                  <td className="p-4 text-slate-700">{e.attempts}</td>
                  <td className="p-4 text-slate-500 whitespace-nowrap">{fmt(e.created_at)}</td>
                  <td className="p-4 text-slate-500 whitespace-nowrap">{fmt(e.sent_at)}</td>
                  <td className="p-4">
                    <div className="flex gap-2 justify-end">
                      <button title="View email" onClick={() => viewBody(e)} className="p-2 bg-white rounded-xl shadow text-slate-500 hover:text-amber-600"><Eye className="w-4 h-4" /></button>
                      {e.status === 'failed' && (
                        <button title="Retry" onClick={() => retry(e.id)} disabled={busy !== null} className="px-3 py-2 bg-slate-900 text-white rounded-xl text-[10px] font-black uppercase tracking-widest hover:bg-amber-500 disabled:opacity-40 flex items-center gap-1">
                          {busy === e.id ? <Loader2 className="w-3 h-3 animate-spin" /> : <RotateCcw className="w-3 h-3" />} Retry
                        </button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {viewing && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" onClick={() => setViewing(null)}>
          <div className="bg-white rounded-[2rem] shadow-2xl w-full max-w-2xl max-h-[85vh] flex flex-col" onClick={ev => ev.stopPropagation()}>
            <div className="flex items-start justify-between gap-4 p-6 border-b border-slate-100">
              <div>
                <p className="text-xs text-slate-400 font-bold">To {viewing.recipient}</p>
                <h4 className="font-black text-slate-900">{viewing.subject}</h4>
              </div>
              <button aria-label="Close" onClick={() => setViewing(null)} className="p-2 rounded-xl hover:bg-slate-100"><X className="w-5 h-5" /></button>
            </div>
            <div className="flex-1 min-h-[300px]">
              {viewing.body === null
                ? <div className="p-12 flex justify-center"><Loader2 className="w-6 h-6 animate-spin text-amber-500" /></div>
                : <iframe title="Email preview" sandbox="" srcDoc={viewing.body} className="w-full h-full min-h-[300px] rounded-b-[2rem]" />}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
