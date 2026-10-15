import axios from 'axios'

const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL || 'http://localhost:8000/api',
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
  // Never hang forever: the PHP dev server is single-threaded and a sick
  // backend (e.g. DB stopping mid-request) can leave sockets open without
  // answering. A timed-out request rejects with NO response, which the app
  // treats as offline (queue + cached reads) instead of wedging mutations.
  timeout: 30000,
})

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('healthlink_token')
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})

api.interceptors.response.use(
  (res) => {
    window.dispatchEvent(new CustomEvent('healthlink:server-reachable'))
    return res
  },
  (err) => {
    if (!err.response || err.response.status >= 500) {
      // No internet, server down, or server broken (e.g. DB stopped) —
      // the app treats all of these as offline.
      window.dispatchEvent(new CustomEvent('healthlink:server-unreachable'))
    } else if (err.response?.status === 401) {
      localStorage.removeItem('healthlink_token')
      localStorage.removeItem('healthlink_user')
      if (!window.location.pathname.includes('/login')) window.location.href = '/login'
    }
    return Promise.reject(err)
  }
)

export default api
