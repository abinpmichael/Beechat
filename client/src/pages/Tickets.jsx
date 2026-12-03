import { useState, useEffect, useRef, useCallback } from 'react';
import { useSearchParams } from 'react-router-dom';
import axios from 'axios';
import { motion, AnimatePresence } from 'framer-motion';
import { 
  Inbox, Send, Clock, CheckCircle2, AlertCircle, 
  User, MessageSquare, Shield, Filter, Search,
  ChevronRight, MoreVertical, Paperclip, Lock,
  Plus, ArrowUpRight, Video, Calendar, ArrowLeft
} from 'lucide-react';
import { API_BASE_URL } from '../config';
import { applyTicketUpdate, fetchTicketData, useTicketLiveUpdates } from '../utils/ticketLive';

export default function Tickets() {
  const [tickets, setTickets] = useState([]);
  const [loading, setLoading] = useState(true);
  const [selectedTicket, setSelectedTicket] = useState(null);
  const [reply, setReply] = useState('');
  const [isPrivate, setIsPrivate] = useState(false);
  const [sending, setSending] = useState(false);
  const [search, setSearch] = useState('');

  const [isCreating, setIsCreating] = useState(false);
  const [newTicket, setNewTicket] = useState({ subject: '', email: '', message: '', videoCallType: 'none' });
  const [activeVideoUrl, setActiveVideoUrl] = useState(null);

  const authHeaders = useCallback(() => ({ Authorization: `Bearer ${localStorage.getItem('token')}` }), []);
  const feedRef = useRef(null);

  useEffect(() => {
    fetchTickets();
    // Keep the ticket list (new tickets, last message) fresh while the tab is visible
    const t = setInterval(() => { if (!document.hidden) fetchTickets(); }, 15000);
    return () => clearInterval(t);
  }, []);

  // New customer replies appear in the open ticket without a page refresh
  useTicketLiveUpdates(selectedTicket, setSelectedTicket, { getHeaders: authHeaders });

  // Scroll to the newest message when the open ticket changes or a reply arrives
  const replyCount = selectedTicket?.replies?.length || 0;
  useEffect(() => {
    if (feedRef.current) feedRef.current.scrollTop = feedRef.current.scrollHeight;
  }, [selectedTicket?.id, replyCount]);

  const handleCreateTicket = async (e) => {
    e.preventDefault();
    if (!newTicket.subject || !newTicket.email || !newTicket.message) return alert("Please fill all fields");
    setSending(true);
    try {
      const res = await axios.post(`${API_BASE_URL}/tickets.php`, {
        action: 'create_internal',
        ...newTicket
      }, {
        headers: { Authorization: `Bearer ${localStorage.getItem('token')}` }
      });
      if (res.data.error) throw new Error(res.data.error);
      setIsCreating(false);
      setNewTicket({ subject: '', email: '', message: '', videoCallType: 'none' });
      fetchTickets();
      if (res.data.tracking_id) fetchTicketDetails(res.data.tracking_id);
    } catch (err) {
      alert("Error: " + (err.response?.data?.error || err.message));
    } finally {
      setSending(false);
    }
  };

  const filteredTickets = tickets.filter(t => 
    (t.tracking_id || '').toLowerCase().includes(search.toLowerCase()) ||
    (t.subject || '').toLowerCase().includes(search.toLowerCase()) ||
    (t.visitor_uid || '').toLowerCase().includes(search.toLowerCase())
  );

  const fetchTickets = async () => {
    try {
      const res = await axios.get(`${API_BASE_URL}/tickets.php?action=list`, {
        headers: { Authorization: `Bearer ${localStorage.getItem('token')}` }
      });
      if (Array.isArray(res.data)) setTickets(res.data);
    } catch (err) {
      console.error(err);
    } finally {
      setLoading(false);
    }
  };

  const fetchTicketDetails = async (trackingId) => {
    try {
      const data = await fetchTicketData(trackingId, 0, authHeaders());
      if (!data || data.error) return;
      setSelectedTicket(prev => applyTicketUpdate(prev, data));
    } catch (err) {
      console.error(err);
    }
  };

  // Open a ticket from a notification link (?ticket=TRACKING_ID)
  const [searchParams, setSearchParams] = useSearchParams();
  useEffect(() => {
    const want = searchParams.get('ticket');
    if (!want) return;
    fetchTicketDetails(want);
    setSearchParams({}, { replace: true });
  }, [searchParams]);

  const handleReply = async (e) => {
    e.preventDefault();
    if (!reply.trim() || sending) return;

    setSending(true);
    try {
      const res = await axios.post(`${API_BASE_URL}/tickets.php?action=reply`, {
        ticket_id: selectedTicket.id,
        message: reply,
        is_private: isPrivate ? 1 : 0
      }, {
        headers: { Authorization: `Bearer ${localStorage.getItem('token')}` }
      });
      if (!res.data || res.data.error) throw new Error(res.data?.error || 'Failed');
      setReply('');
      setIsPrivate(false);
      fetchTicketDetails(selectedTicket.tracking_id);
    } catch (err) {
      alert("Failed to send reply");
    } finally {
      setSending(false);
    }
  };

  const handleUpdateStatus = async (status) => {
    if (!selectedTicket || sending) return;
    setSending(true);
    try {
      const res = await axios.post(`${API_BASE_URL}/tickets.php?action=update_status`, {
        ticket_id: selectedTicket.id,
        status: status
      }, {
        headers: { Authorization: `Bearer ${localStorage.getItem('token')}` }
      });
      if (res.data.error) throw new Error(res.data.error);
      setSelectedTicket(prev => prev ? { ...prev, status: status } : null);
      fetchTickets();
    } catch (err) {
      alert("Failed to update status: " + (err.response?.data?.error || err.message));
    } finally {
      setSending(false);
    }
  };

  const handleInitiateVideo = async (type = 'instant') => {
    if (!selectedTicket || sending) return;
    setSending(true);
    try {
      const res = await axios.post(`${API_BASE_URL}/tickets.php?action=initiate_video`, {
        ticket_id: selectedTicket.id,
        video_call_type: type
      }, {
        headers: { Authorization: `Bearer ${localStorage.getItem('token')}` }
      });
      if (res.data.error) throw new Error(res.data.error);
      setSelectedTicket(prev => prev ? { ...prev, video_call_type: type, video_call_url: res.data.video_call_url } : null);
      fetchTicketDetails(selectedTicket.tracking_id);
    } catch (err) {
      alert("Failed to initiate video call: " + (err.response?.data?.error || err.message));
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="h-[calc(100dvh-180px)] md:h-[calc(100vh-250px)] flex gap-6 lg:gap-8 overflow-hidden md:select-none">
      {/* Sidebar List */}
      <div className={`w-full md:w-80 lg:w-96 flex-col gap-4 shrink-0 ${selectedTicket ? 'hidden md:flex' : 'flex'}`}>
        <div className="flex items-center justify-between">
           <h2 className="text-2xl font-black text-slate-900 tracking-tight uppercase">Support <span className="text-amber-500">Tickets</span></h2>
           <button onClick={() => setIsCreating(true)} className="p-2.5 bg-amber-500 hover:bg-amber-600 text-white rounded-xl shadow-md hover:scale-105 transition-all"><Plus className="w-4 h-4" /></button>
        </div>

        <div className="relative">
           <Search className="absolute left-4 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
           <input 
             type="text" 
             placeholder="Search tracking ID..." 
             className="w-full pl-11 pr-4 py-3 bg-white border border-slate-200 rounded-xl font-bold text-xs outline-none focus:border-amber-500 focus:ring-1 focus:ring-amber-500 transition-all shadow-sm text-slate-800"
             value={search}
             onChange={(e) => setSearch(e.target.value)}
           />
        </div>

        <div className="flex-1 overflow-y-auto space-y-2.5 pr-1 custom-scrollbar">
           {loading ? Array(5).fill(0).map((_,i) => <div key={i} className="h-20 bg-white rounded-2xl animate-pulse border border-slate-100" />) :
            filteredTickets.map(t => (
              <div 
                key={t.id}
                onClick={() => fetchTicketDetails(t.tracking_id)}
                className={`p-4 rounded-2xl border transition-all cursor-pointer relative group ${
                  selectedTicket?.id === t.id ? 'bg-white border-amber-500 shadow-md' : 'bg-white border-slate-100 hover:border-slate-200'
                }`}
              >
                 <div className="flex items-center justify-between mb-2">
                      <div className="flex items-center gap-1.5">
                         <span className="text-[8px] font-black text-slate-400 uppercase tracking-wider">{t.tracking_id}</span>
                         {t.domain && (
                           <span className="text-[8px] font-black text-slate-500 bg-slate-100 px-1.5 py-0.5 rounded-full lowercase truncate max-w-[80px]">
                             {t.domain}
                           </span>
                         )}
                      </div>
                    <div className="flex items-center gap-1.5">
                       {t.email && <span className="text-[8px] font-bold text-amber-600 lowercase truncate max-w-[100px]">{t.email}</span>}
                       <div className={`w-1.5 h-1.5 rounded-full ${t.status === 'open' ? 'bg-emerald-500' : 'bg-slate-300'}`} />
                    </div>
                 </div>
                 <h4 className="font-black text-slate-900 text-xs mb-0.5 truncate">{t.subject}</h4>
                 <p className="text-[9px] font-bold text-slate-400 truncate">{t.last_message || 'No messages yet'}</p>
                <div className="absolute right-3 bottom-3 opacity-0 group-hover:opacity-100 transition-all">
                   <ArrowUpRight className="w-3.5 h-3.5 text-amber-500" />
                </div>
              </div>
            ))
           }
        </div>
      </div>

      {/* Detail View */}
      {/* On phones an open ticket fills the screen, with the reply box pinned at the bottom */}
      <div className={`flex-1 min-w-0 bg-white shadow-md border border-slate-150 overflow-hidden flex-col ${selectedTicket ? 'flex fixed inset-0 z-[150] h-[100dvh] md:static md:z-auto md:h-full md:rounded-[2rem]' : 'hidden md:flex h-full rounded-[2rem]'}`}>
        {selectedTicket ? (
          <>
            {/* Ticket Header */}
            <div className="px-4 md:px-6 py-3 md:py-4 border-b border-slate-100 flex flex-col lg:flex-row lg:items-center justify-between gap-3 md:gap-4 shrink-0 bg-white">
               <div className="flex items-center gap-3 md:gap-4 min-w-0">
                  <button onClick={() => setSelectedTicket(null)} aria-label="Back to tickets"
                    className="md:hidden p-2 -ml-2 rounded-xl text-slate-500 hover:bg-slate-100 shrink-0">
                    <ArrowLeft className="w-5 h-5" />
                  </button>
                  <div className="w-10 h-10 bg-amber-50 text-amber-500 rounded-xl flex items-center justify-center font-black text-base shadow-sm shrink-0">
                     {selectedTicket.visitor_uid[0]}
                  </div>
                  <div>
                     <h3 className="text-base font-black text-slate-900 tracking-tight">{selectedTicket.subject}</h3>
                     <div className="flex items-center gap-2 mt-0.5 flex-wrap">
                        <span className="text-[9px] font-black text-slate-400 uppercase tracking-wider">Lead: {selectedTicket.visitor_uid}</span>
                        {selectedTicket.email && (
                          <>
                            <div className="w-1 h-1 bg-slate-200 rounded-full" />
                            <span className="text-[9px] font-bold text-amber-600 lowercase select-all">{selectedTicket.email}</span>
                          </>
                        )}
                        {selectedTicket.domain && (
                          <>
                            <div className="w-1 h-1 bg-slate-200 rounded-full" />
                            <span className="text-[9px] font-black text-slate-500 uppercase tracking-wider">{selectedTicket.domain}</span>
                          </>
                        )}
                        <div className="w-1 h-1 bg-slate-200 rounded-full" />
                        <span className={`text-[9px] font-black uppercase tracking-wider ${selectedTicket.status === 'open' ? 'text-emerald-500' : 'text-slate-400'}`}>{selectedTicket.status}</span>
                     </div>
                  </div>
               </div>
               <div className="flex items-center gap-2 flex-wrap">
                  {selectedTicket.video_call_type && selectedTicket.video_call_type !== 'none' ? (
                     <button 
                       onClick={() => setActiveVideoUrl(selectedTicket.video_call_url)}
                       className="px-4 py-2 bg-gradient-to-r from-amber-500 to-amber-600 text-white font-black text-[9px] uppercase tracking-widest rounded-lg transition-all shadow-sm hover:scale-105 active:scale-95 flex items-center gap-1"
                     >
                        <Video className="w-3.5 h-3.5 animate-pulse" /> {selectedTicket.video_call_type === 'instant' ? 'Join Video' : 'View Schedule Link'}
                     </button>
                  ) : (
                     <div className="flex items-center gap-1.5">
                       <button 
                         disabled={sending}
                         onClick={() => handleInitiateVideo('instant')}
                         className="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-black text-[9px] uppercase tracking-widest rounded-lg transition-all flex items-center gap-1"
                       >
                          <Video className="w-3.5 h-3.5 text-emerald-500" /> Instant Call
                       </button>
                       <button 
                         disabled={sending}
                         onClick={() => handleInitiateVideo('scheduled')}
                         className="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-black text-[9px] uppercase tracking-widest rounded-lg transition-all flex items-center gap-1"
                       >
                          <Calendar className="w-3.5 h-3.5 text-amber-500" /> Schedule Call
                       </button>
                     </div>
                  )}
                  <button 
                    disabled={sending}
                    onClick={() => handleUpdateStatus(selectedTicket.status === 'open' ? 'closed' : 'open')}
                    className={`px-4 py-2 text-white font-black text-[9px] uppercase tracking-widest rounded-lg transition-all ${
                      selectedTicket.status === 'open' 
                        ? 'bg-slate-900 hover:bg-amber-500' 
                        : 'bg-emerald-500 hover:bg-emerald-600'
                    }`}
                  >
                    {selectedTicket.status === 'open' ? 'Close Ticket' : 'Reopen Ticket'}
                  </button>
               </div>
            </div>

            {/* Messages Feed */}
            <div ref={feedRef} className="flex-1 overflow-y-auto p-4 md:p-6 space-y-6 bg-slate-50/30 custom-scrollbar select-text">
               {selectedTicket.replies.map((r, i) => (
                 <div key={r.id} className={`flex gap-3 ${r.user_id ? 'flex-row-reverse' : 'flex-row'}`}>
                    <div className={`w-8 h-8 rounded-lg flex-shrink-0 flex items-center justify-center font-black text-xs ${
                      r.user_id ? (r.is_private ? 'bg-slate-900 text-white' : 'bg-amber-500 text-white') : 'bg-white text-slate-400 border border-slate-100'
                    }`}>
                      {r.agent_name ? r.agent_name[0] : 'V'}
                    </div>
                    <div className={`max-w-[85%] md:max-w-xl min-w-0 break-words space-y-1 ${r.user_id ? 'text-right' : ''}`}>
                       <div className="flex items-center gap-2 mb-0.5 justify-between px-1">
                          <span className="text-[8px] font-black text-slate-400 uppercase tracking-widest">
                             {r.agent_name || 'Visitor'} {r.is_private ? '• Private Note' : ''}
                          </span>
                       </div>
                       <div className={`p-4 rounded-2xl text-xs font-medium leading-relaxed shadow-sm ${
                         r.user_id 
                           ? (r.is_private ? 'bg-slate-800 text-slate-100' : 'bg-amber-500 text-white') 
                           : 'bg-white text-slate-700 border border-slate-100'
                       }`}>
                         {r.message.split('\n').map((line, idx) => {
                           if (line.match(/\.(jpeg|jpg|gif|png|webp)$/i)) {
                              return <img key={idx} src={line} className="max-w-full rounded-xl my-2 shadow-sm border-2 border-white/20 cursor-pointer" onClick={() => window.open(line)} />
                           }
                           if (line.match(/\.(pdf|docx|xlsx|txt|zip|csv)$/i)) {
                              return (
                                <a key={idx} href={line} target="_blank" rel="noreferrer" className="flex items-center gap-3 p-3 bg-black/5 rounded-xl my-2 hover:bg-black/10 transition-all border border-black/5 group">
                                   <div className="w-8 h-8 bg-white rounded-lg flex items-center justify-center shadow-sm group-hover:scale-110 transition-transform">
                                      <Paperclip className="w-4 h-4 text-slate-400" />
                                   </div>
                                   <div className="text-left">
                                      <p className="text-[8px] font-black uppercase tracking-widest leading-none mb-1">Attachment</p>
                                      <p className="text-[10px] font-bold truncate max-w-[200px]">{line.split('/').pop()}</p>
                                   </div>
                                </a>
                              )
                           }
                           return <p key={idx}>{line}</p>
                         })}
                       </div>
                    </div>
                 </div>
               ))}
            </div>

            {/* Reply Footer */}
            <div className="p-4 border-t border-slate-100 bg-white shrink-0">
               <form onSubmit={handleReply} className="border border-slate-200 rounded-2xl overflow-hidden focus-within:border-amber-500 focus-within:ring-1 focus-within:ring-amber-500 transition-all bg-white flex flex-col">
                  <textarea 
                    rows="2"
                    className="w-full px-4 py-3 bg-white font-medium text-base md:text-sm text-slate-800 outline-none resize-none placeholder:text-slate-400"
                    placeholder={isPrivate ? "Type an internal note for the team..." : "Reply to visitor via email/portal..."}
                    value={reply}
                    onChange={(e) => setReply(e.target.value)}
                  />
                  <div className="bg-slate-50 px-4 py-2 flex items-center justify-between border-t border-slate-100">
                     {/* Left Controls: Tabs & Attachments */}
                     <div className="flex items-center gap-2">
                        <div className="bg-slate-200/60 p-0.5 rounded-lg flex items-center gap-0.5">
                           <button 
                             type="button"
                             onClick={() => setIsPrivate(false)}
                             className={`px-3 py-1.5 rounded-md text-[9px] font-black uppercase tracking-wider transition-all ${!isPrivate ? 'bg-white text-slate-800 shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                           >
                             Public
                           </button>
                           <button 
                             type="button"
                             onClick={() => setIsPrivate(true)}
                             className={`px-3 py-1.5 rounded-md text-[9px] font-black uppercase tracking-wider transition-all ${isPrivate ? 'bg-slate-900 text-white shadow-sm' : 'text-slate-500 hover:text-slate-700'}`}
                           >
                             Note
                           </button>
                        </div>
                        
                        <label className="p-1.5 text-slate-500 hover:text-slate-700 hover:bg-slate-200/55 rounded-lg transition-all cursor-pointer flex items-center justify-center">
                           <Paperclip className="w-4 h-4" />
                           <input type="file" className="hidden" onChange={async (e) => {
                              const file = e.target.files[0];
                              if (!file) return;
                              const formData = new FormData();
                              formData.append('file', file);
                              try {
                                 setSending(true);
                                 const res = await axios.post(`${API_BASE_URL}/upload.php`, formData);
                                 if (res.data.url) setReply(p => p + "\n" + res.data.url);
                              } catch (err) { alert("Upload failed"); }
                              finally { setSending(false); }
                           }} />
                        </label>
                     </div>
                     
                     {/* Right Action Button */}
                     <button 
                       disabled={sending || !reply.trim()}
                       type="submit" 
                       className={`px-5 py-2 text-white font-black rounded-lg shadow-sm hover:scale-105 active:scale-95 disabled:opacity-50 disabled:hover:scale-100 transition-all flex items-center gap-1.5 text-[10px] uppercase tracking-wider ${
                         isPrivate ? 'bg-slate-900' : 'bg-amber-500'
                       }`}
                     >
                       {sending ? 'Sending...' : <><Send className="w-3.5 h-3.5" /> {isPrivate ? 'Note' : 'Reply'}</>}
                     </button>
                  </div>
               </form>
            </div>
          </>
        ) : (
          <div className="flex-1 flex flex-col items-center justify-center text-center p-12 bg-slate-50/20">
             <div className="w-24 h-24 bg-slate-50 text-slate-200 rounded-[2rem] flex items-center justify-center mb-6 border border-slate-100 shadow-inner">
                <Inbox className="w-10 h-10 text-slate-300" />
             </div>
             <h3 className="text-xl font-black text-slate-900 uppercase tracking-tighter">No Ticket Selected</h3>
             <p className="text-slate-400 font-bold max-w-xs mt-2 text-[10px] uppercase tracking-widest leading-relaxed">Select a conversation from the left to view neural support history.</p>
          </div>
        )}
      </div>
      
      {/* Create Ticket Modal */}
      <AnimatePresence>
        {isCreating && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-6 bg-slate-900/40 backdrop-blur-sm">
            <motion.div initial={{ opacity: 0, scale: 0.95 }} animate={{ opacity: 1, scale: 1 }} exit={{ opacity: 0, scale: 0.95 }} className="w-full max-w-lg bg-white rounded-[3rem] shadow-2xl overflow-hidden border border-slate-100">
              <div className="p-8 border-b-2 border-slate-50 flex items-center justify-between">
                <h3 className="text-2xl font-black text-slate-900 tracking-tight">Create <span className="text-amber-500">Ticket</span></h3>
                <button onClick={() => setIsCreating(false)} className="w-8 h-8 flex items-center justify-center bg-slate-100 text-slate-400 hover:bg-slate-200 hover:text-slate-600 rounded-full transition-all font-bold">×</button>
              </div>
              <form onSubmit={handleCreateTicket} className="p-8 space-y-6">
                <div>
                  <label className="text-[10px] font-black text-slate-400 uppercase tracking-widest ml-1 mb-2 block">Subject</label>
                  <input type="text" className="w-full px-6 py-4 bg-slate-50 border border-slate-100 rounded-2xl font-bold outline-none focus:border-amber-500 transition-all" value={newTicket.subject} onChange={(e) => setNewTicket({...newTicket, subject: e.target.value})} placeholder="e.g. Needs immediate support" required />
                </div>
                <div>
                  <label className="text-[10px] font-black text-slate-400 uppercase tracking-widest ml-1 mb-2 block">Visitor Email</label>
                  <input type="email" className="w-full px-6 py-4 bg-slate-50 border border-slate-100 rounded-2xl font-bold outline-none focus:border-amber-500 transition-all" value={newTicket.email} onChange={(e) => setNewTicket({...newTicket, email: e.target.value})} placeholder="customer@example.com" required />
                </div>
                <div>
                  <label className="text-[10px] font-black text-slate-400 uppercase tracking-widest ml-1 mb-2 block">Initial Message</label>
                  <textarea rows="4" className="w-full p-6 bg-slate-50 border border-slate-100 rounded-[2rem] font-bold text-sm outline-none focus:border-amber-500 transition-all" value={newTicket.message} onChange={(e) => setNewTicket({...newTicket, message: e.target.value})} placeholder="Describe the issue..." required />
                  
                  <div className="mt-3">
                     <label className="p-3.5 bg-slate-50 text-slate-400 rounded-xl hover:bg-slate-100 transition-all cursor-pointer shadow-sm border border-slate-100 flex items-center justify-center gap-2 text-[10px] font-black uppercase tracking-widest w-fit">
                        <Paperclip className="w-4 h-4 text-amber-500" />
                        <span>{sending ? 'Uploading...' : 'Attach Image/File'}</span>
                        <input type="file" className="hidden" onChange={async (e) => {
                           const file = e.target.files[0];
                           if (!file) return;
                           const formData = new FormData();
                           formData.append('file', file);
                           try {
                              setSending(true);
                              const res = await axios.post(`${API_BASE_URL}/upload.php`, formData);
                              if (res.data.url) {
                                 setNewTicket(prev => ({
                                    ...prev,
                                    message: prev.message + (prev.message ? "\n" : "") + res.data.url
                                 }));
                              }
                           } catch (err) { alert("Upload failed"); }
                           finally { setSending(false); }
                        }} disabled={sending} />
                     </label>
                  </div>
                </div>
                <div>
                  <label className="text-[10px] font-black text-slate-400 uppercase tracking-widest ml-1 mb-2 block">Video Support Option</label>
                  <select 
                    className="w-full px-6 py-4 bg-slate-50 border border-slate-100 rounded-2xl font-bold outline-none focus:border-amber-500 text-slate-500 text-xs transition-all cursor-pointer"
                    value={newTicket.videoCallType || 'none'}
                    onChange={(e) => setNewTicket({...newTicket, videoCallType: e.target.value})}
                  >
                    <option value="none">NO VIDEO SUPPORT (EMAIL/CHAT ONLY)</option>
                    <option value="instant">ENABLE INSTANT VIDEO ROOM 🎥</option>
                    <option value="scheduled">ENABLE SCHEDULE MEETING LINK 📅</option>
                  </select>
                </div>
                <button disabled={sending} type="submit" className="w-full py-4 bg-amber-500 text-white rounded-2xl font-black shadow-xl shadow-amber-100 hover:scale-[1.02] active:scale-[0.98] transition-all flex items-center justify-center gap-2 uppercase tracking-widest text-xs">
                  {sending ? 'Creating...' : <><Plus className="w-4 h-4" /> Create Ticket</>}
                </button>
              </form>
            </motion.div>
          </div>
        )}
      </AnimatePresence>

      <AnimatePresence>
        {activeVideoUrl && (
          <div className="fixed inset-0 z-[500] flex items-center justify-center p-6 bg-slate-950/80 backdrop-blur-md">
            <motion.div 
              initial={{ opacity: 0, scale: 0.95 }} 
              animate={{ opacity: 1, scale: 1 }} 
              exit={{ opacity: 0, scale: 0.95 }} 
              className="relative w-full max-w-5xl h-[85vh] bg-slate-900 rounded-[3.5rem] overflow-hidden border-4 border-slate-800 shadow-2xl flex flex-col"
            >
              <div className="p-6 bg-slate-800/80 text-white flex justify-between items-center border-b border-slate-700/50">
                 <div>
                    <h3 className="text-xl font-black uppercase tracking-tight flex items-center gap-2">
                       <span className="w-2.5 h-2.5 bg-emerald-500 rounded-full animate-pulse" /> Live Video Support Room (Agent)
                    </h3>
                    <p className="text-[10px] font-mono text-slate-400 uppercase mt-0.5">Ticket ID: {selectedTicket?.tracking_id}</p>
                 </div>
                 <button 
                   onClick={() => setActiveVideoUrl(null)} 
                   className="px-6 py-2.5 bg-rose-500 hover:bg-rose-600 text-white text-[10px] font-black uppercase tracking-widest rounded-xl transition-all shadow-md"
                 >
                   Leave Meeting
                 </button>
              </div>
              <iframe 
                src={activeVideoUrl}
                allow="camera; microphone; fullscreen; display-capture; autoplay" 
                className="flex-1 w-full border-none bg-slate-950"
                title="BeeChat Agent Video Support Room"
              />
            </motion.div>
          </div>
        )}
      </AnimatePresence>
    </div>
  );
}
