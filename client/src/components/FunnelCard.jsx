// SuperAdmin: sign-up funnel (customer accounts only, from super_funnel.php).
import { useEffect, useState } from 'react';
import axios from 'axios';
import { API_BASE_URL } from '../config';

const STEPS = [
  ['accounts', 'Signed up'],
  ['created_widget', 'Added a website'],
  ['got_chat', 'Got a chat'],
  ['used_ai', 'Used AI'],
  ['paid_plan', 'Paid plan'],
];

export default function FunnelCard() {
  const [data, setData] = useState(null);
  useEffect(() => {
    axios.get(`${API_BASE_URL}/super_funnel.php`, { headers: { Authorization: `Bearer ${localStorage.getItem('token')}` } })
      .then((r) => setData(r.data)).catch(() => setData({ error: true }));
  }, []);
  if (!data || data.error) return null;
  return (
    <div className="glass p-10 rounded-[3rem] border border-white shadow-xl space-y-6">
      <h3 className="text-2xl font-black text-slate-900">Customer Funnel</h3>
      <p className="text-sm text-slate-500 font-medium">Customer accounts only (your own account is left out).</p>
      <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
        {[['all_time', 'All time'], ['last_30_days', 'Signed up in the last 30 days']].map(([k, label]) => (
          <div key={k} className="p-6 bg-slate-50 rounded-3xl space-y-2">
            <p className="text-[10px] font-black text-slate-400 uppercase tracking-widest">{label}</p>
            {STEPS.map(([key, name], i) => {
              const v = data[k]?.[key] ?? 0;
              const prev = i === 0 ? null : (data[k]?.[STEPS[i - 1][0]] ?? 0);
              return (
                <div key={key} className="flex justify-between text-sm font-bold text-slate-700">
                  <span>{name}</span>
                  <span>{v}{prev ? <span className="text-slate-400 font-medium"> ({Math.round((v / prev) * 100)}%)</span> : null}</span>
                </div>
              );
            })}
          </div>
        ))}
      </div>
    </div>
  );
}
