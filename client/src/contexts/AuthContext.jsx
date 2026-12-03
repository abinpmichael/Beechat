import { createContext, useContext, useState, useEffect } from 'react';
import axios from 'axios';
import { API_BASE_URL } from '../config';
import { disablePush } from '../utils/pwa';

const AuthContext = createContext();

export const AuthProvider = ({ children }) => {
  const [user, setUser] = useState(null);
  const [loading, setLoading] = useState(true);

  // If the server says our login is no longer valid (expired, or an old-style token
  // from before signed tokens), sign out cleanly so the login screen shows.
  useEffect(() => {
    const id = axios.interceptors.response.use(
      (res) => res,
      (error) => {
        const status = error?.response?.status;
        const url = error?.config?.url || '';
        const sentToken = !!(error?.config?.headers?.Authorization || axios.defaults.headers.common['Authorization']);
        if (status === 401 && sentToken && url.startsWith(API_BASE_URL) && !/\/(login|google_login|register)\.php/.test(url)) {
          localStorage.removeItem('token');
          delete axios.defaults.headers.common['Authorization'];
          setUser(null);
        }
        return Promise.reject(error);
      }
    );
    return () => axios.interceptors.response.eject(id);
  }, []);

  useEffect(() => {
    const token = localStorage.getItem('token');
    if (token) {
      axios.defaults.headers.common['Authorization'] = `Bearer ${token}`;
      fetchUser();
    } else {
      setLoading(false);
    }
  }, []);

  // Agent Heartbeat
  useEffect(() => {
    if (!user) return;
    
    const sendHeartbeat = () => {
      axios.get(`${API_BASE_URL}/agent_heartbeat.php`).catch(() => {});
    };

    sendHeartbeat(); // Initial
    const interval = setInterval(sendHeartbeat, 30000); // Every 30s
    return () => clearInterval(interval);
  }, [user]);

  const fetchUser = async () => {
    try {
      const res = await axios.get(`${API_BASE_URL}/me.php`);
      setUser(res.data);
    } catch (error) {
      localStorage.removeItem('token');
      delete axios.defaults.headers.common['Authorization'];
    } finally {
      setLoading(false);
    }
  };

  const login = async (email, password) => {
    const res = await axios.post(`${API_BASE_URL}/login.php`, { email, password });
    const { token } = res.data;
    localStorage.setItem('token', token);
    axios.defaults.headers.common['Authorization'] = `Bearer ${token}`;
    // Fetch full user profile immediately to avoid blank screen
    await fetchUser();
    return true;
  };

  const googleLogin = async (credential) => {
    const res = await axios.post(`${API_BASE_URL}/google_login.php`, { credential });
    const { token } = res.data;
    localStorage.setItem('token', token);
    axios.defaults.headers.common['Authorization'] = `Bearer ${token}`;
    await fetchUser();
    return true;
  };

  const register = async (data) => {
    const res = await axios.post(`${API_BASE_URL}/register.php`, data);
    const { token } = res.data;
    localStorage.setItem('token', token);
    axios.defaults.headers.common['Authorization'] = `Bearer ${token}`;
    await fetchUser();
    return true;
  };

  const logout = () => {
    // Stop phone notifications for this login on this device (best effort, works offline too)
    disablePush().catch(() => {});
    localStorage.removeItem('token');
    delete axios.defaults.headers.common['Authorization'];
    setUser(null);
  };

  return (
    <AuthContext.Provider value={{ user, loading, login, googleLogin, register, logout, refreshUser: fetchUser }}>
      {children}
    </AuthContext.Provider>
  );
};

export const useAuth = () => useContext(AuthContext);
