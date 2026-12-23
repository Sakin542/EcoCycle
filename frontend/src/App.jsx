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
import AdminReportVerification from './pages/AdminReportVerification'
import AdminReportVerificationDetail from './pages/AdminReportVerificationDetail'
import AdminDuplicateReview from './pages/AdminDuplicateReview'
import AdminCleanupAssignments from './pages/AdminCleanupAssignments'
import CollectorCleanupAssignments from './pages/CollectorCleanupAssignments'
import RequestCollection from './pages/RequestCollection'
import RecurringPickups from './pages/RecurringPickups'
import CollectionHistory from './pages/CollectionHistory'
import CollectionDetail from './pages/CollectionDetail'
import MissedPickups from './pages/MissedPickups'
import AdminCollectionScheduling from './pages/AdminCollectionScheduling'
import AdminCollectionHistory from './pages/AdminCollectionHistory'
import CollectorCollections from './pages/CollectorCollections'
import AdminCollectors from './pages/AdminCollectors'
import AdminPickupAssignments from './pages/AdminPickupAssignments'
import { ToastProvider } from './components/ui/Toast'
import { AuthProvider, RequireAuth } from './auth'
import { NotificationsProvider } from './notifications'
import Notifications from './pages/Notifications'
import RecyclingMapPage from './pages/RecyclingMapPage'
import Rewards from './pages/Rewards'
import MyWaste from './pages/MyWaste'
import History from './pages/History'
import Impact from './pages/Impact'
import AdminVehicles from './pages/AdminVehicles'
import AdminVehicleDetail from './pages/AdminVehicleDetail'
import AdminVehicleCostReport from './pages/AdminVehicleCostReport'
import CollectorVehicle from './pages/CollectorVehicle'
import AdminCollectionRoutes from './pages/AdminCollectionRoutes'
import AdminRouteBuilder from './pages/AdminRouteBuilder'
import AdminRouteStatistics from './pages/AdminRouteStatistics'
import AdminRouteTemplates from './pages/AdminRouteTemplates'
import CollectorRoutes from './pages/CollectorRoutes'
import CollectorRouteDetail from './pages/CollectorRouteDetail'

// The dashboard and admin pages have their own sidebar shell, so the public navbar and footer are left out there.
function Shell() {
  const { pathname } = useLocation()
  const publicPage = !['/dashboard', '/admin', '/collector'].some((prefix) => pathname.startsWith(prefix))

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
        {/* STEP 09: verification and cleanup */}
        {[
          ['/admin/waste-report-verification', AdminReportVerification],
          ['/admin/waste-report-verification/:id', AdminReportVerificationDetail],
          ['/admin/waste-report-duplicates/:id', AdminDuplicateReview],
          ['/admin/cleanup-assignments', AdminCleanupAssignments],
          ['/collector/cleanup-assignments', CollectorCleanupAssignments],
          // STEP 10: waste collection
          ['/dashboard/request-collection', RequestCollection],
          ['/dashboard/recurring-pickups', RecurringPickups],
          ['/dashboard/collection-history', CollectionHistory],
          ['/dashboard/collections/:id', CollectionDetail],
          ['/dashboard/missed-pickups', MissedPickups],
          ['/admin/collection-scheduling', AdminCollectionScheduling],
          ['/admin/collection-history', AdminCollectionHistory],
          ['/collector/collections', CollectorCollections],
          // Real-time notifications
          ['/dashboard/notifications', Notifications],
          ['/dashboard/recycling-map', RecyclingMapPage],
          ['/dashboard/rewards', Rewards],
          ['/dashboard/my-waste', MyWaste],
          ['/dashboard/history', History],
          ['/dashboard/impact', Impact],
          // STEP 12: vehicle management
          ['/admin/vehicles', AdminVehicles],
          ['/admin/vehicles/cost-report', AdminVehicleCostReport],
          ['/admin/vehicles/:id', AdminVehicleDetail],
          ['/collector/vehicle', CollectorVehicle],
          // STEP 11: collector management
          ['/collector/pickups', CollectorCollections],
          ['/admin/collectors', AdminCollectors],
          ['/admin/pickup-assignments', AdminPickupAssignments],
          // STEP 13: collection routes (fixed paths before /:id)
          ['/admin/collection-routes', AdminCollectionRoutes],
          ['/admin/collection-routes/statistics', AdminRouteStatistics],
          ['/admin/collection-routes/templates', AdminRouteTemplates],
          ['/admin/collection-routes/:id', AdminRouteBuilder],
          ['/collector/routes', CollectorRoutes],
          ['/collector/routes/:id', CollectorRouteDetail],
        ].map(([path, Page]) => (
          <Route
            key={path}
            path={path}
            element={
              <RequireAuth>
                <Page />
              </RequireAuth>
            }
          />
        ))}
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
          <NotificationsProvider>
            <Shell />
          </NotificationsProvider>
        </ToastProvider>
      </AuthProvider>
    </BrowserRouter>
  )
}
