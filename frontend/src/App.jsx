import { BrowserRouter, Route, Routes, useLocation } from 'react-router-dom'
import Navbar from './components/Navbar'
import Footer from './components/Footer'
import Splash from './components/Splash'
import SketchBackground from './components/SketchBackground'
import Home from './pages/Home'
import Login from './pages/Login'
import Register from './pages/Register'
import ForgotPassword from './pages/ForgotPassword'
import ResetPassword from './pages/ResetPassword'
import VerifyEmail from './pages/VerifyEmail'
import Dashboard from './pages/Dashboard'
import Profile from './pages/Profile'
import Addresses from './pages/Addresses'
import WasteCategories from './pages/WasteCategories'
import WasteCategoryDetail from './pages/WasteCategoryDetail'
import AdminWasteCategories from './pages/AdminWasteCategories'
import WasteReports from './pages/WasteReports'
import CreateWasteReport from './pages/CreateWasteReport'
import WasteReportDetail from './pages/WasteReportDetail'
import AdminWasteReports from './pages/AdminWasteReports'
import { ToastProvider } from './components/ui/Toast'
import { AuthProvider, RequireAuth } from './auth'

// The dashboard and admin pages have their own sidebar shell, so the public navbar and footer are left out there.
function Shell() {
  const { pathname } = useLocation()
  const publicPage = !pathname.startsWith('/dashboard') && !pathname.startsWith('/admin')

  return (
    <>
      <SketchBackground />
      <Splash />
      {publicPage && <Navbar />}
      <Routes>
        <Route path="/" element={<Home />} />
        <Route path="/login" element={<Login />} />
        <Route path="/register" element={<Register />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />
        <Route path="/reset-password" element={<ResetPassword />} />
        <Route path="/verify-email" element={<VerifyEmail />} />
        <Route
          path="/dashboard"
          element={
            <RequireAuth>
              <Dashboard />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/profile"
          element={
            <RequireAuth>
              <Profile />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/addresses"
          element={
            <RequireAuth>
              <Addresses />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/waste-categories"
          element={
            <RequireAuth>
              <WasteCategories />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/waste-categories/:slug"
          element={
            <RequireAuth>
              <WasteCategoryDetail />
            </RequireAuth>
          }
        />
        <Route
          path="/admin/waste-categories"
          element={
            <RequireAuth>
              <AdminWasteCategories />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/waste-reports"
          element={
            <RequireAuth>
              <WasteReports />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/waste-reports/create"
          element={
            <RequireAuth>
              <CreateWasteReport />
            </RequireAuth>
          }
        />
        <Route
          path="/dashboard/waste-reports/:id"
          element={
            <RequireAuth>
              <WasteReportDetail />
            </RequireAuth>
          }
        />
        <Route
          path="/admin/waste-reports"
          element={
            <RequireAuth>
              <AdminWasteReports />
            </RequireAuth>
          }
        />
        <Route path="*" element={<Home />} />
      </Routes>
      {publicPage && <Footer />}
    </>
  )
}

export default function App() {
  return (
    <BrowserRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
      <AuthProvider>
        <ToastProvider>
          <Shell />
        </ToastProvider>
      </AuthProvider>
    </BrowserRouter>
  )
}
