import axios from 'axios';

const apiClient = axios.create({
  baseURL: import.meta.env.VITE_API_BASE_URL || '/api',
  withCredentials: true,
  headers: {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
  },
});

// Request interceptor: Attach Sanctum token if available in localStorage or sessionStorage
apiClient.interceptors.request.use((config) => {
  const token = localStorage.getItem('bws_fe_token') || sessionStorage.getItem('bws_fe_token');
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

// Response interceptor: Clear expired session and redirect to login on 401
apiClient.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response && error.response.status === 401) {
      localStorage.removeItem('bws_fe_token');
      localStorage.removeItem('bws_fe_user');
      sessionStorage.removeItem('bws_fe_token');
      sessionStorage.removeItem('bws_fe_user');
      const base = (import.meta.env.BASE_URL || '/').replace(/\/$/, '');
      const loginPath = base + '/login';
      if (window.location.pathname !== loginPath) {
        window.location.href = loginPath;
      }
    }
    return Promise.reject(error);
  }
);

export default apiClient;

