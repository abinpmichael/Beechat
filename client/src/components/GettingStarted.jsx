// Dashboard home: AI trial status + a 3-step "get your first chat" checklist.
// Each step ticks itself from real data:
//   1. a website was added and its install code copied (or a chat already arrived)
//   2. at least 3 knowledge items (FAQs / documents) for the AI
//   3. at least one chat received
import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import axios from 'axios';
import { CheckCircle2, Circle, Copy, Check, Sparkles, X } from 'lucide-react';
import { API_BASE_URL } from '../config';
import { useAuth } from '../contexts/AuthContext';

const authH = () => ({ Authorization: `Bearer ${localStorage.getItem('token')}` });

const GUIDES = [
  { id: 'html', label: 'Any website (HTML)', steps: [
    'Open the HTML of every page (or your shared footer/template).',
    'Paste the code just before the closing </body> tag.',
    'Save and publish. The chat bubble appears in the bottom corner.',
  ] },
  { id: 'wordpress', label: 'WordPress', steps: [
    'Install a free "header and footer code" plugin, such as WPCode.',
    'Open its Footer box, paste the code and save.',
    'Or, with a child theme: Appearance > Theme File Editor > footer.php, paste just before </body>.',
  ] },
  { id: 'shopify', label: 'Shopify', steps: [
    'Online Store > Themes > the ... menu on your live theme > Edit code.',
    'Open layout/theme.liquid.',
    'Paste the code just before </body> and click Save.',
  ] },
  { id: 'blogger', label: 'Blogger', steps: [
    'Theme > the arrow next to Customize > Edit HTML.',
    'Find </body>, paste the code just before it and save.',
    'Or: Layout > Add a Gadget > HTML/JavaScript, paste the code and save.',
  ] },
];

export default function GettingStarted({ stats }) {
  const { user } = useAuth();
  const navigate = useNavigate();
  const [sites, setSites] = useState(null);
  const [knowledgeCount, setKnowledgeCount] = useState(0);
  const [guide, setGuide] = useState('html');
  const [copied, setCopied] = useState(false);
  const [hidden, setHidden] = useState(() => localStorage.getItem('bc_checklist_hidden') === '1');
  const [embedCopied, setEmbedCopied] = useState(() => localStorage.getItem('bc_embed_copied') === '1');

  useEffect(() => {
    let stop = false;
    (async () => {
      try {
        const r = await axios.get(`${API_BASE_URL}/websites.php`, { headers: authH() });
        const list = Array.isArray(r.data) ? r.data : [];
        if (stop) return;
        setSites(list);
        let total = 0;
        for (const s of list.slice(0, 5)) {
          try {
            const k = await axios.get(`${API_BASE_URL}/knowledge.php?website_id=${s.id}`, { headers: authH() });
            total += Array.isArray(k.data) ? k.data.length : 0;
          } catch { /* ignore */ }
        }
        if (!stop) setKnowledgeCount(total);
      } catch { if (!stop) setSites([]); }
    })();
    return () => { stop = true; };
  }, []);

  const trial = user?.ai_trial;
  const planHasAi = !!user?.plan?.ai_enabled;
  const chats = Number(stats?.total_leads || 0);
  const site = sites && sites[0];
  const snippet = site ? `<script src="${window.location.origin}/widget.js" data-api-key="${site.api_key}" async></script>` : '';

  const steps = [
    { done: !!site && (embedCopied || chats > 0), title: 'Install the chat widget on your website',
      hint: site ? 'Copy the code below and paste it into your site.' : 'First add your website address.' },
    { done: knowledgeCount >= 3, title: `Teach the AI: add 3 FAQs or documents (${Math.min(knowledgeCount, 3)}/3)`,
      hint: 'Websites > Management > Knowledge. Questions customers often ask work best.' },
    { done: chats > 0, title: 'Send a test chat',
      hint: 'Open your website, click the chat bubble and send a message. It shows up in Live Console.' },
  ];
  const allDone = steps.every((s) => s.done);

  const copy = () => {
    if (!snippet) return;
    navigator.clipboard.writeText(snippet);
    localStorage.setItem('bc_embed_copied', '1');
    setEmbedCopied(true);
    setCopied(true);
    setTimeout(() => setCopied(false), 2000);
  };

  const trialBox = trial && !planHasAi ? (
    trial.active ? (
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 p-6 rounded-[2rem] bg-amber-50 border-2 border-amber-200">
        <div className="flex items-center gap-4">
          <Sparkles className="w-7 h-7 text-amber-500 shrink-0" />
          <div>
            <p className="font-black text-slate-900">AI trial active</p>
            <p className="text-sm text-slate-600 font-medium">
              {trial.days_left} day{trial.days_left === 1 ? '' : 's'} or {Math.max(0, trial.replies_limit - trial.replies_used)} AI replies left, whichever comes first.
            </p>
          </div>
        </div>
        <button onClick={() => navigate('/dashboard/settings')} className="px-6 py-3 bg-slate-900 text-white rounded-xl font-black text-xs uppercase tracking-widest">See plans</button>
      </div>
    ) : (
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 p-6 rounded-[2rem] bg-slate-900 text-white">
        <div>
          <p className="font-black">Your AI trial has ended</p>
          <p className="text-sm text-slate-300 font-medium">Live chat still works, and new chats go to your team. Upgrade to keep AI answering 24/7.</p>
        </div>
        <button onClick={() => navigate('/dashboard/settings')} className="px-6 py-3 bg-amber-500 text-white rounded-xl font-black text-xs uppercase tracking-widest">Upgrade</button>
      </div>
    )
  ) : null;

  if (sites === null) return trialBox;
  if (allDone || hidden || user?.is_superadmin === 1) return trialBox;

  return (
    <div className="space-y-4">
      {trialBox}
      <div className="glass p-6 md:p-10 rounded-[2rem] md:rounded-[3rem] bg-white border-2 border-amber-100 shadow-xl space-y-6">
        <div className="flex items-start justify-between gap-4">
          <div>
            <h3 className="text-xl md:text-2xl font-black text-slate-900 tracking-tight">Get your first chat in 3 steps</h3>
            <p className="text-sm text-slate-500 font-medium">Each step ticks itself when it's done.</p>
          </div>
          <button aria-label="Hide checklist" onClick={() => { localStorage.setItem('bc_checklist_hidden', '1'); setHidden(true); }} className="p-2 text-slate-300 hover:text-slate-600"><X className="w-5 h-5" /></button>
        </div>

        <ol className="space-y-4">
          {steps.map((s, i) => (
            <li key={i} className="flex gap-4">
              {s.done ? <CheckCircle2 className="w-6 h-6 text-emerald-500 shrink-0" /> : <Circle className="w-6 h-6 text-slate-300 shrink-0" />}
              <div>
                <p className={`font-black ${s.done ? 'text-slate-400 line-through' : 'text-slate-900'}`}>{i + 1}. {s.title}</p>
                {!s.done && <p className="text-sm text-slate-500 font-medium">{s.hint}</p>}
              </div>
            </li>
          ))}
        </ol>

        {!site && (
          <button onClick={() => navigate('/dashboard/websites')} className="px-6 py-3 bg-amber-500 text-white rounded-xl font-black text-xs uppercase tracking-widest">Add your website</button>
        )}

        {site && !steps[0].done && (
          <div className="space-y-4">
            <div className="flex flex-wrap gap-2">
              {GUIDES.map((g) => (
                <button key={g.id} onClick={() => setGuide(g.id)}
                  className={`px-4 py-2 rounded-xl text-xs font-black ${guide === g.id ? 'bg-slate-900 text-white' : 'bg-slate-50 text-slate-600 border border-slate-100'}`}>{g.label}</button>
              ))}
            </div>
            <ol className="list-decimal pl-5 space-y-1 text-sm text-slate-600 font-medium">
              {GUIDES.find((g) => g.id === guide).steps.map((t, i) => <li key={i}>{t}</li>)}
            </ol>
            <div className="relative p-4 pr-28 bg-slate-950 rounded-2xl">
              <code className="text-amber-400 text-xs break-all">{snippet}</code>
              <button onClick={copy} className="absolute top-3 right-3 flex items-center gap-2 px-4 py-2 bg-amber-500 text-white rounded-xl text-xs font-black">
                {copied ? <Check className="w-4 h-4" /> : <Copy className="w-4 h-4" />} {copied ? 'Copied' : 'Copy'}
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
