import { lazy, Suspense } from 'react'
import { BrowserRouter, Route, Routes, useLocation } from 'react-router-dom'
import Navbar from './components/Navbar'
import Footer from './components/Footer'
import Splash from './components/Splash'
import SketchBackground from './components/SketchBackground'
import Home from './pages/Home'
import { ToastProvider } from './components/ui/Toast'
import { AuthProvider, RequireAuth } from './auth'
import { NotificationsProvider } from './notifications'

// Pages load on demand: the first visit downloads only the page you open (and Home), not all 50.
const Login = lazy(() => import('./pages/Login'))
const Register = lazy(() => import('./pages/Register'))
const ForgotPassword = lazy(() => import('./pages/ForgotPassword'))
const ResetPassword = lazy(() => import('./pages/ResetPassword'))
const VerifyEmail = lazy(() => import('./pages/VerifyEmail'))
const Dashboard = lazy(() => import('./pages/Dashboard'))
const Profile = lazy(() => import('./pages/Profile'))
const Addresses = lazy(() => import('./pages/Addresses'))
const WasteCategories = lazy(() => import('./pages/WasteCategories'))
const WasteCategoryDetail = lazy(() => import('./pages/WasteCategoryDetail'))
const AdminWasteCategories = lazy(() => import('./pages/AdminWasteCategories'))
const WasteReports = lazy(() => import('./pages/WasteReports'))
const CreateWasteReport = lazy(() => import('./pages/CreateWasteReport'))
const WasteReportDetail = lazy(() => import('./pages/WasteReportDetail'))
const AdminWasteReports = lazy(() => import('./pages/AdminWasteReports'))
const AdminReportVerification = lazy(() => import('./pages/AdminReportVerification'))
const AdminReportVerificationDetail = lazy(() => import('./pages/AdminReportVerificationDetail'))
const AdminDuplicateReview = lazy(() => import('./pages/AdminDuplicateReview'))
const AdminCleanupAssignments = lazy(() => import('./pages/AdminCleanupAssignments'))
const CollectorCleanupAssignments = lazy(() => import('./pages/CollectorCleanupAssignments'))
const RequestCollection = lazy(() => import('./pages/RequestCollection'))
const RecurringPickups = lazy(() => import('./pages/RecurringPickups'))
const CollectionHistory = lazy(() => import('./pages/CollectionHistory'))
const CollectionDetail = lazy(() => import('./pages/CollectionDetail'))
const MissedPickups = lazy(() => import('./pages/MissedPickups'))
const AdminCollectionScheduling = lazy(() => import('./pages/AdminCollectionScheduling'))
const AdminCollectionHistory = lazy(() => import('./pages/AdminCollectionHistory'))
const CollectorCollections = lazy(() => import('./pages/CollectorCollections'))
const AdminCollectors = lazy(() => import('./pages/AdminCollectors'))
const AdminPickupAssignments = lazy(() => import('./pages/AdminPickupAssignments'))
const Notifications = lazy(() => import('./pages/Notifications'))
const RecyclingMapPage = lazy(() => import('./pages/RecyclingMapPage'))
const Rewards = lazy(() => import('./pages/Rewards'))
const MyWaste = lazy(() => import('./pages/MyWaste'))
const History = lazy(() => import('./pages/History'))
const Impact = lazy(() => import('./pages/Impact'))
const AdminVehicles = lazy(() => import('./pages/AdminVehicles'))
const AdminVehicleDetail = lazy(() => import('./pages/AdminVehicleDetail'))
const AdminVehicleCostReport = lazy(() => import('./pages/AdminVehicleCostReport'))
const CollectorVehicle = lazy(() => import('./pages/CollectorVehicle'))
const AdminCollectionRoutes = lazy(() => import('./pages/AdminCollectionRoutes'))
const AdminRouteBuilder = lazy(() => import('./pages/AdminRouteBuilder'))
const AdminRouteStatistics = lazy(() => import('./pages/AdminRouteStatistics'))
const AdminRouteTemplates = lazy(() => import('./pages/AdminRouteTemplates'))
const CollectorRoutes = lazy(() => import('./pages/CollectorRoutes'))
const CollectorRouteDetail = lazy(() => import('./pages/CollectorRouteDetail'))
const AdminSmartBins = lazy(() => import('./pages/AdminSmartBins'))
const AdminSmartBinDetail = lazy(() => import('./pages/AdminSmartBinDetail'))
const CollectorSmartBins = lazy(() => import('./pages/CollectorSmartBins'))
const ResidentBins = lazy(() => import('./pages/ResidentBins'))
const ResidentBinReports = lazy(() => import('./pages/ResidentBinReports'))
const CollectorBinInspections = lazy(() => import('./pages/CollectorBinInspections'))
const AdminBinMonitoring = lazy(() => import('./pages/AdminBinMonitoring'))
const AdminSmartBinAlerts = lazy(() => import('./pages/AdminSmartBinAlerts'))
const AdminBinCollectionTasks = lazy(() => import('./pages/AdminBinCollectionTasks'))
const CollectorBinTasks = lazy(() => import('./pages/CollectorBinTasks'))
const RecyclingCenters = lazy(() => import('./pages/RecyclingCenters'))
const RecyclingCenterDetail = lazy(() => import('./pages/RecyclingCenterDetail'))
const ManageRecyclingCenter = lazy(() => import('./pages/ManageRecyclingCenter'))
const AdminRecyclingCenters = lazy(() => import('./pages/AdminRecyclingCenters'))
const RecyclingSubmit = lazy(() => import('./pages/RecyclingSubmit'))
const MyRecycling = lazy(() => import('./pages/MyRecycling'))
const RecyclingSubmissionDetail = lazy(() => import('./pages/RecyclingSubmissionDetail'))
const RecyclingCounter = lazy(() => import('./pages/RecyclingCounter'))
const AdminRecycling = lazy(() => import('./pages/AdminRecycling'))
// STEP 19: waste bank
const WasteBank = lazy(() => import('./pages/WasteBank'))
const WasteBankDeposit = lazy(() => import('./pages/WasteBankDeposit'))
const MaterialPrices = lazy(() => import('./pages/MaterialPrices'))
const CenterCashPayouts = lazy(() => import('./pages/CenterCashPayouts'))
const CenterPriceSuggestions = lazy(() => import('./pages/CenterPriceSuggestions'))
const AdminMaterialPrices = lazy(() => import('./pages/AdminMaterialPrices'))
const AdminWasteBank = lazy(() => import('./pages/AdminWasteBank'))
// STEP 20: recycling marketplace and moderation
const Marketplace = lazy(() => import('./pages/Marketplace'))
const MarketplaceListingDetail = lazy(() => import('./pages/MarketplaceListingDetail'))
const MarketplaceListingForm = lazy(() => import('./pages/MarketplaceListingForm'))
const OrganizationProfile = lazy(() => import('./pages/OrganizationProfile'))
const MyOrganization = lazy(() => import('./pages/MyOrganization'))
const AdminVerifications = lazy(() => import('./pages/AdminVerifications'))
const AdminModeration = lazy(() => import('./pages/AdminModeration'))

/** Shown for the moment a page's code is loading. */
function PageLoading() {
  return (
    <div className="grid min-h-[60vh] place-items-center" role="status" aria-live="polite">
      <span className="h-8 w-8 animate-spin rounded-full border-4 border-forest/20 border-t-forest" aria-label="Loading" />
    </div>
  )
}

// The dashboard and admin pages have their own sidebar shell, so the public navbar and footer are left out there.
function Shell() {
  const { pathname } = useLocation()
  const publicPage = !['/dashboard', '/admin', '/collector', '/recycling-centers', '/manage'].some((prefix) => pathname.startsWith(prefix))

  return (
    <>
      <SketchBackground />
      <Splash />
      {publicPage && <Navbar />}
      <Suspense fallback={<PageLoading />}>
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
          // STEP 14: smart bins
          ['/admin/smart-bins', AdminSmartBins],
          ['/admin/smart-bins/:id', AdminSmartBinDetail],
          ['/collector/smart-bins', CollectorSmartBins],
          // STEP 15: bin monitoring
          ['/dashboard/bins', ResidentBins],
          ['/dashboard/bin-reports', ResidentBinReports],
          ['/collector/bin-inspections', CollectorBinInspections],
          ['/admin/bin-monitoring', AdminBinMonitoring],
          // STEP 16: smart bin alerts and bin collection tasks
          ['/admin/smart-bin-alerts', AdminSmartBinAlerts],
          ['/admin/bin-collection-tasks', AdminBinCollectionTasks],
          ['/collector/bin-tasks', CollectorBinTasks],
          // STEP 17: recycling centers
          ['/recycling-centers', RecyclingCenters],
          ['/recycling-centers/:id', RecyclingCenterDetail],
          ['/manage/recycling-center', ManageRecyclingCenter],
          ['/admin/recycling-centers', AdminRecyclingCenters],
          // STEP 18: recycling submissions (fixed paths before /:id)
          ['/dashboard/recycling', MyRecycling],
          ['/dashboard/recycling/new', RecyclingSubmit],
          ['/dashboard/recycling/:id', RecyclingSubmissionDetail],
          ['/manage/recycling-counter', RecyclingCounter],
          ['/admin/recycling', AdminRecycling],
          ['/dashboard/waste-bank', WasteBank],
          ['/dashboard/waste-bank/deposits/:id', WasteBankDeposit],
          ['/dashboard/material-prices', MaterialPrices],
          ['/manage/cash-payouts', CenterCashPayouts],
          ['/manage/price-suggestions', CenterPriceSuggestions],
          ['/admin/material-prices', AdminMaterialPrices],
          ['/admin/waste-bank', AdminWasteBank],
          // STEP 20: marketplace (fixed paths before /:id)
          ['/dashboard/marketplace', Marketplace],
          ['/dashboard/marketplace/new', MarketplaceListingForm],
          ['/dashboard/marketplace/organization', MyOrganization],
          ['/dashboard/marketplace/listings/:id', MarketplaceListingDetail],
          ['/dashboard/marketplace/listings/:id/edit', MarketplaceListingForm],
          ['/dashboard/marketplace/organizations/:id', OrganizationProfile],
          ['/admin/marketplace', AdminVerifications],
          ['/admin/moderation', AdminModeration],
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
      </Suspense>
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
