import { Routes, Route, Navigate, Outlet } from 'react-router-dom'
import { AppLayout } from './layouts'
import { useAuth } from '../services/auth'
import { canVisit } from '../lib/role'
import { LandingPage, LoginPage } from '../pages/public'
import { DashboardPage } from '../pages/Dashboard'
import { HouseholdsPage } from '../features/households/HouseholdsPage'
import { OfflinePage } from '../features/offline/OfflinePage'
import { SubmissionsPage } from '../features/submissions/WorkflowPages'
import { WraPage } from '../features/wra/WraPage'
import { AllRecordsPage } from '../features/records/AllRecordsPage'
import { EligibilityPage } from '../features/eligibility/EligibilityPage'
import { AnalyticsPage } from '../features/analytics/InfoPages'
import { ReportsPage as SurveyReportsPage } from '../features/reports/ReportsPage'
import { ServicePage } from '../features/services/ServicePage'
import { Syringe, Pill, HeartHandshake } from 'lucide-react'
import { UsersPage } from '../features/users/UsersPage'
import { ClustersPage } from '../features/org/ClustersPage'

function Guard() {
  const { user } = useAuth()
  const token = localStorage.getItem('healthlink_token')
  if (!user && !token) return <Navigate to="/login" replace />
  return <AppLayout><Outlet /></AppLayout>
}

function RoleRoute({ nav, element }) {
  const { user } = useAuth()
  if (user && !canVisit(user, nav)) return <Navigate to="/dashboard" replace />
  return element
}

export function Router() {
  return (
    <Routes>
      <Route path="/" element={<LandingPage />} />
      <Route path="/login" element={<LoginPage />} />
      <Route element={<Guard />}>
        <Route path="/dashboard" element={<DashboardPage />} />
        <Route path="/households" element={<RoleRoute nav="households" element={<HouseholdsPage />} />} />
        <Route path="/data-collection" element={<RoleRoute nav="offline" element={<OfflinePage />} />} />
        <Route path="/deworming" element={<RoleRoute nav="deworming" element={<ServicePage type="deworming" icon={Syringe} />} />} />
        <Route path="/vitamin-a" element={<RoleRoute nav="vitamin-a" element={<ServicePage type="vitamin_a" icon={Pill} />} />} />
        <Route path="/family-planning" element={<RoleRoute nav="family-planning" element={<ServicePage type="family_planning" icon={HeartHandshake} />} />} />
        <Route path="/users" element={<RoleRoute nav="users" element={<UsersPage />} />} />
        <Route path="/clusters" element={<RoleRoute nav="clusters" element={<ClustersPage />} />} />
        <Route path="/submissions" element={<RoleRoute nav="submissions" element={<SubmissionsPage />} />} />
        <Route path="/wra" element={<RoleRoute nav="wra" element={<WraPage />} />} />
        <Route path="/records" element={<RoleRoute nav="records" element={<AllRecordsPage />} />} />
        <Route path="/eligibility" element={<RoleRoute nav="eligibility" element={<EligibilityPage />} />} />
        <Route path="/analytics" element={<RoleRoute nav="analytics" element={<AnalyticsPage />} />} />
        <Route path="/reports" element={<RoleRoute nav="reports" element={<SurveyReportsPage />} />} />
      </Route>
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
