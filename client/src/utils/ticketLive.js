// Live updates for ticket conversations (customer ticket page + agent Tickets screen).
// Shared hosting has no realtime server, so we poll a light "replies newer than id X"
// request every few seconds, and pause while the browser tab is hidden.
import { useEffect, useRef } from 'react';
import axios from 'axios';
import { API_BASE_URL } from '../config';

const sortKey = (r) => [new Date(String(r.created_at || '').replace(' ', 'T')).getTime() || 0, Number(r.id) || 0];

// Merge new replies into the list: no duplicates (by id), oldest first.
export function mergeReplies(current = [], incoming = []) {
  const byId = new Map();
  const noId = [];
  for (const r of [...current, ...incoming]) {
    if (r && r.id != null) byId.set(String(r.id), r);
    else if (r) noId.push(r);
  }
  return [...byId.values(), ...noId].sort((a, b) => {
    const [ta, ia] = sortKey(a);
    const [tb, ib] = sortKey(b);
    return ta - tb || ia - ib;
  });
}

export function lastReplyId(ticket) {
  return (ticket?.replies || []).reduce((max, r) => Math.max(max, Number(r.id) || 0), 0);
}

// Apply a server response (full or delta) to the ticket held in state.
export function applyTicketUpdate(prev, data) {
  if (!data || data.error) return prev;
  if (!prev || prev.tracking_id !== data.tracking_id) return data;
  const { replies = [], is_delta: _isDelta, ...rest } = data; // eslint-disable-line no-unused-vars
  // Always merge (even a full reload) so a slower, older response never drops newer replies.
  return { ...prev, ...rest, replies: mergeReplies(prev.replies, replies) };
}

// Fetch the ticket by tracking id. With sinceId > 0 only newer replies come back.
export async function fetchTicketData(trackingId, sinceId = 0, headers) {
  const url = `${API_BASE_URL}/tickets.php?action=track&id=${encodeURIComponent(trackingId)}`
    + (sinceId > 0 ? `&since_id=${sinceId}` : '');
  const res = await axios.get(url, headers ? { headers } : undefined);
  return res.data;
}

// Polls for new replies on the open ticket and merges them into state.
export function useTicketLiveUpdates(ticket, setTicket, { intervalMs = 4000, getHeaders } = {}) {
  const ticketRef = useRef(ticket);
  ticketRef.current = ticket;
  const headersRef = useRef(getHeaders);
  headersRef.current = getHeaders;
  const trackingId = ticket?.tracking_id;

  useEffect(() => {
    if (!trackingId) return;
    let stopped = false;
    let inFlight = false;

    const tick = async () => {
      if (stopped || inFlight || document.hidden) return;
      inFlight = true;
      try {
        const sinceId = lastReplyId(ticketRef.current);
        const data = await fetchTicketData(trackingId, sinceId, headersRef.current?.());
        if (stopped || !data || data.error) return;
        setTicket((prev) => (prev && prev.tracking_id === trackingId ? applyTicketUpdate(prev, data) : prev));
      } catch (e) {
        // Network blips are fine; the next tick retries.
      } finally {
        inFlight = false;
      }
    };

    const timer = setInterval(tick, intervalMs);
    const onVisible = () => { if (!document.hidden) tick(); };
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('focus', onVisible);
    return () => {
      stopped = true;
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
      window.removeEventListener('focus', onVisible);
    };
  }, [trackingId, intervalMs, setTicket]);
}
