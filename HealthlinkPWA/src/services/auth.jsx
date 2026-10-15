import { createContext, useContext, useEffect, useState } from 'react'
import api from './api'
import { cacheAssignment, clearAssignment } from '../lib/assignment'

const AuthContext = createContext(null)

export function AuthProvider({ children }) {
  const [user, setUser] = useState(() => {
    try { return JSON.parse(localStorage.getItem('healthlink_user')) || null } catch { return null }
  })
  const [loading, setLoading] = useState(false)

  // Persisted session: token + profile live in localStorage, tokens never
  // expire server-side. A reload (even fully offline) restores the cached
  // session — only an explicit logout or a 401 (revoked/deactivated) clears it.
  const clearSession = () => {
    localStorage.removeItem('healthlink_token')
    localStorage.removeItem('healthlink_user')
    clearAssignment()
    setUser(null)
  }

  useEffect(() => {
    const token = localStorage.getItem('healthlink_token')
    if (!token) return
    // Refresh profile silently when reachable; network failures keep the
    // cached session so field work continues offline.
    api.get('/me').then((r) => {
      const u = r.data.data || r.data
      setUser(u)
      localStorage.setItem('healthlink_user', JSON.stringify(u))
      clearAssignment()
      cacheAssignment(u.barangays)
    }).catch((e) => {
      if (e.response?.status === 401) clearSession()
    })
  }, [])

  const login = async (username, password) => {
    setLoading(true)
    try {
      const { data } = await api.post('/login', { username, password })
      const token = data.token || data.data?.token
      const u = data.user || data.data?.user
      localStorage.setItem('healthlink_token', token)
      localStorage.setItem('healthlink_user', JSON.stringify(u))
      clearAssignment()
      cacheAssignment(u.barangays)
      setUser(u)
      return u
    } finally { setLoading(false) }
  }

  const logout = async () => {
    // Explicit logout works offline too: best-effort server revocation,
    // then always wipe the local session.
    await api.post('/logout').catch(() => null)
    clearSession()
  }

  return <AuthContext.Provider value={{ user, loading, login, logout, setUser }}>{children}</AuthContext.Provider>
}

// eslint-disable-next-line react-refresh/only-export-components
export const useAuth = () => useContext(AuthContext)
