// Client for the EcoCycle Laravel API (docs: API.md at the repository root).
//
// Auth model: Sanctum Bearer tokens. The token lives in memory and in
// sessionStorage (see auth.jsx), so it is gone when the tab closes and is
// never kept in long-lived localStorage. Every API response is an envelope
// { success, message, data, meta }; these helpers return `data`.
//
// Without VITE_API_URL, requests are simulated (demo mode) so the UI works
// before the backend is running.
const API_URL = import.meta.env.VITE_API_URL?.replace(/\/+$/, '')

export const isDemoMode = !API_URL

let accessToken = null
let onUnauthorized = () => {}

export const setAccessToken = (token) => {
  accessToken = token || null
}

// auth.jsx registers a handler that signs the user out when the API says 401.
export const setUnauthorizedHandler = (fn) => {
  onUnauthorized = fn
}

// `withMeta` resolves to { data, meta } instead of data alone (lists with counts).
async function request(method, path, body, { withMeta = false } = {}) {
  const isForm = typeof FormData !== 'undefined' && body instanceof FormData
  const send = () =>
    fetch(`${API_URL}${path}`, {
      method,
      headers: {
        Accept: 'application/json',
        // FormData sets its own multipart boundary header.
        ...(body !== undefined && !isForm && { 'Content-Type': 'application/json' }),
        ...(accessToken && { Authorization: `Bearer ${accessToken}` }),
      },
      body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
    })
  let res
  try {
    res = await send()
  } catch {
    // A dropped connection (server restarting, busy dev server, flaky network). Reading is
    // safe to repeat, so GETs try twice more after a short pause; writes are never resent.
    if (method !== 'GET') throw new Error("We couldn't reach the EcoCycle server. Please check your connection and try again.")
    for (const wait of [700, 2000]) {
      await new Promise((r) => setTimeout(r, wait))
      try {
        res = await send()
        break
      } catch {
        /* try again */
      }
    }
    if (!res) throw new Error("We couldn't reach the EcoCycle server. Please check your connection and try again.")
  }

  const payload = await res.json().catch(() => ({}))

  if (!res.ok) {
    if (res.status === 401 && accessToken) onUnauthorized()
    // Validation errors arrive as { message, errors: { field: [msg] } }
    const err = new Error(
      res.status === 429 && (!payload.message || /too many attempts/i.test(payload.message))
        ? 'Too many attempts. Please wait a minute and try again.'
        : payload.message || 'Something went wrong. Please try again.'
    )
    err.status = res.status
    // 409 "please confirm" answers (STEP 12): show the details, then resend with confirm = true.
    err.requiresConfirmation = !!payload.requires_confirmation
    err.details = payload.details ?? null
    err.fields = Object.fromEntries(Object.entries(payload.errors || {}).map(([k, v]) => [k, v[0]]))
    throw err
  }

  return withMeta ? { data: payload.data ?? null, meta: payload.meta ?? null } : payload.data ?? null
}


const demo = (result) => new Promise((resolve) => setTimeout(() => resolve(result), 900))
const demoUser = ({ name, email, phone }) => ({
  name: name || email.split('@')[0],
  email,
  phone: phone || null,
  role: 'resident',
  email_verified: false,
})

// --- Sign up / sign in -----------------------------------------------------

/** Resolves to { user, token, token_type, expires_at }. */
export const register = ({ name, email, phone, password }) =>
  isDemoMode
    ? demo({ user: demoUser({ name, email, phone }), token: null })
    : request('POST', '/auth/register', { name, email, phone, password, password_confirmation: password })

/** `remember` asks for a 7-day token instead of 24 hours. */
export const login = (email, password, remember) =>
  isDemoMode ? demo({ user: demoUser({ email }), token: null }) : request('POST', '/auth/login', { email, password, remember })

export const logout = () => (isDemoMode ? demo(null) : request('POST', '/auth/logout'))

export const fetchCurrentUser = () => (isDemoMode ? demo(null) : request('GET', '/auth/user'))

// --- Email verification ----------------------------------------------------

/** Re-sends the verification email to the signed-in user. */
export const resendVerification = () =>
  isDemoMode ? demo({ email_verified: false }) : request('POST', '/auth/email/verification-notification')

/** `params` are the query values from the emailed /verify-email link. */
export const verifyEmail = ({ id, hash, expires, signature }) => {
  if (isDemoMode) return demo({ email_verified: true })
  const query = new URLSearchParams({ expires, signature })
  return request('GET', `/auth/email/verify/${encodeURIComponent(id)}/${encodeURIComponent(hash)}?${query}`)
}

// --- Passwords -------------------------------------------------------------

// Laravel's password broker emails a reset link; the response never reveals whether the account exists.
export const forgotPassword = (email) => (isDemoMode ? demo(null) : request('POST', '/auth/forgot-password', { email }))

export const resetPassword = ({ token, email, password }) =>
  isDemoMode
    ? demo(null)
    : request('POST', '/auth/reset-password', { token, email, password, password_confirmation: password })

// --- Profile (STEP 06) -----------------------------------------------------

export const getProfile = () => request('GET', '/profile')

/**
 * `fields`: { name?, phone? }. `image`: a File to upload, or null to keep the
 * current one. `removeImage`: true to delete it. Files need multipart, which
 * PHP only parses on POST, so this sends POST with _method=PUT.
 */
export function updateProfile(fields, { image = null, removeImage = false } = {}) {
  if (!image && !removeImage) return request('PUT', '/profile', fields)
  const form = new FormData()
  form.append('_method', 'PUT')
  Object.entries(fields).forEach(([k, v]) => v != null && form.append(k, v))
  if (image) form.append('profile_image', image)
  if (removeImage) form.append('remove_profile_image', '1')
  return request('POST', '/profile', form)
}

export const changePassword = ({ currentPassword, newPassword }) =>
  request('PUT', '/profile/password', {
    current_password: currentPassword,
    new_password: newPassword,
    new_password_confirmation: newPassword,
  })

// --- Addresses ---------------------------------------------------------------

/** Resolves to { data: Address[], meta: { count, max } }. */
export const listAddresses = () => request('GET', '/addresses', undefined, { withMeta: true })
export const createAddress = (address) => request('POST', '/addresses', address)
export const updateAddress = (id, address) => request('PUT', `/addresses/${id}`, address)
export const deleteAddress = (id) => request('DELETE', `/addresses/${id}`)
export const setDefaultAddress = (id) => request('PATCH', `/addresses/${id}/default`)

// --- Locations ---------------------------------------------------------------

let locationsPromise = null
/** Divisions › districts › upazilas, fetched once per page load. */
export function getBangladeshLocations() {
  locationsPromise ??= request('GET', '/locations/bangladesh').catch((e) => {
    locationsPromise = null
    throw e
  })
  return locationsPromise
}

/** Suggested address for a map point (server-side OpenStreetMap lookup). */
export const reverseGeocode = (lat, lng) =>
  request('GET', `/geocode/reverse?lat=${encodeURIComponent(lat)}&lng=${encodeURIComponent(lng)}`)

/** A map point for a typed address (server-side OpenStreetMap search, Bangladesh only). */
export const geocodeSearch = (fields) => request('GET', `/geocode/search${query(fields)}`)

// --- Waste catalogue (STEP 07) ----------------------------------------------

const query = (params = {}) => {
  const q = new URLSearchParams(Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== ''))
  return q.toString() ? `?${q}` : ''
}

/** Public lists resolve to { data, meta: { pagination } }. */
export const listWasteCategories = (params) => request('GET', `/waste-categories${query(params)}`, undefined, { withMeta: true })
export const getWasteCategory = (slug) => request('GET', `/waste-categories/${encodeURIComponent(slug)}`)
export const listCategoryItems = (slug, params) =>
  request('GET', `/waste-categories/${encodeURIComponent(slug)}/items${query(params)}`, undefined, { withMeta: true })

// Admin (needs waste-categories.manage). `image` is a File, sent as multipart
// with _method=PUT on updates because PHP only parses multipart on POST.
function catalogueBody(fields, { image = null, removeImage = false, update = false } = {}) {
  if (!image) return removeImage ? { ...fields, remove_image: true } : fields
  const form = new FormData()
  if (update) form.append('_method', 'PUT')
  Object.entries(fields).forEach(([k, v]) => {
    if (v === undefined) return
    form.append(k, v === null ? '' : typeof v === 'boolean' ? (v ? '1' : '0') : v)
  })
  form.append('image', image)
  return form
}

export const adminListCategories = (params) => request('GET', `/admin/waste-categories${query(params)}`, undefined, { withMeta: true })
export const adminCreateCategory = (fields, opts) => request('POST', '/admin/waste-categories', catalogueBody(fields, opts))
export const adminUpdateCategory = (id, fields, opts = {}) =>
  opts.image
    ? request('POST', `/admin/waste-categories/${id}`, catalogueBody(fields, { ...opts, update: true }))
    : request('PUT', `/admin/waste-categories/${id}`, catalogueBody(fields, opts))
export const adminSetCategoryStatus = (id, status) => request('PATCH', `/admin/waste-categories/${id}/status`, { status })
/** Archives; resolves to { data: null, meta: { history } }. */
export const adminArchiveCategory = (id) => request('DELETE', `/admin/waste-categories/${id}`, undefined, { withMeta: true })
export const adminRestoreCategory = (id) => request('PATCH', `/admin/waste-categories/${id}/restore`)

export const adminListItems = (params) => request('GET', `/admin/waste-items${query(params)}`, undefined, { withMeta: true })
export const adminCreateItem = (fields, opts) => request('POST', '/admin/waste-items', catalogueBody(fields, opts))
export const adminUpdateItem = (id, fields, opts = {}) =>
  opts.image
    ? request('POST', `/admin/waste-items/${id}`, catalogueBody(fields, { ...opts, update: true }))
    : request('PUT', `/admin/waste-items/${id}`, catalogueBody(fields, opts))
export const adminSetItemStatus = (id, status) => request('PATCH', `/admin/waste-items/${id}/status`, { status })
export const adminArchiveItem = (id) => request('DELETE', `/admin/waste-items/${id}`)
export const adminRestoreItem = (id) => request('PATCH', `/admin/waste-items/${id}/restore`)

// --- Waste reports (STEP 08) ------------------------------------------------

/**
 * `fields`: report fields. `images`: File[] sent as images[] (multipart).
 * The reporter is always taken from the token on the server.
 */
export function createWasteReport(fields, images = []) {
  const form = new FormData()
  Object.entries(fields).forEach(([k, v]) => {
    if (v === undefined || v === null || v === '') return
    form.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : v)
  })
  images.forEach((file) => form.append('images[]', file))
  return request('POST', '/waste-reports', form)
}

/** Resolves to { data, meta: { pagination } }. */
export const listWasteReports = (params) => request('GET', `/waste-reports${query(params)}`, undefined, { withMeta: true })
export const getWasteReportSummary = () => request('GET', '/waste-reports/summary')
export const getWasteReport = (id) => request('GET', `/waste-reports/${id}`)
export const updateWasteReport = (id, fields) => request('PUT', `/waste-reports/${id}`, fields)
export const withdrawWasteReport = (id) => request('DELETE', `/waste-reports/${id}`)
export function addWasteReportImages(id, images) {
  const form = new FormData()
  images.forEach((file) => form.append('images[]', file))
  return request('POST', `/waste-reports/${id}/images`, form)
}
export const removeWasteReportImage = (id, imageId) => request('DELETE', `/waste-reports/${id}/images/${imageId}`)

// Admin (needs waste-reports.manage).
export const adminListReports = (params) => request('GET', `/admin/waste-reports${query(params)}`, undefined, { withMeta: true })
export const adminReportSummary = () => request('GET', '/admin/waste-reports/summary')
export const adminReportAssignees = () => request('GET', '/admin/waste-reports/assignees')
export const adminGetReport = (id) => request('GET', `/admin/waste-reports/${id}`)
export const adminSetReportStatus = (id, { status, reason, internalNote }) =>
  request('PATCH', `/admin/waste-reports/${id}/status`, { status, reason: reason || null, internal_note: internalNote || null })
export const adminSetReportPriority = (id, priority, reason) => request('PATCH', `/admin/waste-reports/${id}/priority`, { priority, reason })
export const adminAssignReport = (id, assignedTo, note) => request('POST', `/admin/waste-reports/${id}/assign`, { assigned_to: assignedTo, note: note || null })
export const adminAddReportNote = (id, note) => request('POST', `/admin/waste-reports/${id}/notes`, { note })
/** Correct the AI's category for a report's photos (`category` = catalogue slug, or null to clear). */
export const adminCorrectReportAi = (id, category, note) =>
  request('PATCH', `/admin/waste-reports/${id}/ai-correction`, { category, note: note || null })

// --- Report verification (STEP 09, needs waste-reports.verify) ---------------

/** The verification queue: open reports unless `scope: 'all'` or a verification_status is given. */
export const adminVerificationQueue = (params) => request('GET', `/admin/waste-reports/pending${query(params)}`, undefined, { withMeta: true })
export const adminVerificationStats = () => request('GET', '/admin/waste-reports/verification-stats')
export const adminGetVerification = (id) => request('GET', `/admin/waste-reports/${id}/verification`)
const decision = (id, action, { reason, notes } = {}) =>
  request('PATCH', `/admin/waste-reports/${id}/${action}`, { reason: reason || null, internal_notes: notes || null })
export const adminStartReview = (id, opts) => decision(id, 'start-review', opts)
export const adminApproveReport = (id, opts) => decision(id, 'approve', opts)
/** `reason` is required and shown to the reporter. */
export const adminRejectReport = (id, opts) => decision(id, 'reject', opts)
/** `reason` is required: what extra evidence the reporter should add. */
export const adminRequestEvidence = (id, opts) => decision(id, 'request-evidence', opts)
/** `status`: 'sufficient' | 'insufficient'. */
export const adminReviewEvidence = (id, status, notes) =>
  request('PATCH', `/admin/waste-reports/${id}/evidence-review`, { evidence_status: status, internal_notes: notes || null })

// Duplicate suggestions: staff decide; nothing is marked a duplicate automatically.
export const adminReportDuplicates = (id) => request('GET', `/admin/waste-reports/${id}/duplicates`)
export const adminDetectDuplicates = (id) => request('POST', `/admin/waste-reports/${id}/detect-duplicates`, undefined, { withMeta: true })
export const adminGetDuplicatePair = (pairId) => request('GET', `/admin/waste-report-duplicates/${pairId}`)
/** `decision`: 'confirmed' | 'separate' | 'related'. */
export const adminReviewDuplicate = (pairId, decision, notes) =>
  request('PATCH', `/admin/waste-report-duplicates/${pairId}/review`, { decision, review_notes: notes || null })

/** The reporter answers a request for more evidence: `information` and/or `images` (File[]). */
export function submitAdditionalEvidence(id, information, images = []) {
  const form = new FormData()
  if (information) form.append('information', information)
  images.forEach((file) => form.append('images[]', file))
  return request('POST', `/waste-reports/${id}/additional-evidence`, form)
}

// --- Cleanup assignments (STEP 09) ---------------------------------------------

// Staff (needs cleanups.manage).
export const adminCleanupAssignments = (params) => request('GET', `/admin/cleanup-assignments${query(params)}`, undefined, { withMeta: true })
/** Resolves to { reports, collectors, vehicles } for the assignment form. */
/** `scheduled_at` (ISO) makes each vehicle say if it is free then (STEP 12). */
export const adminCleanupOptions = (params) => request('GET', `/admin/cleanup-assignments/options${query(params)}`)
export const adminGetCleanup = (id) => request('GET', `/admin/cleanup-assignments/${id}`)
/** `fields`: { waste_report_id, collector_id?, vehicle_id?, scheduled_at?, priority?, instructions? }. */
export const adminCreateCleanup = (fields) => request('POST', '/admin/cleanup-assignments', fields)
/** Gives a pending job its collector, or reassigns it: { collector_id, vehicle_id?, scheduled_at?, note? }. */
export const adminAssignCleanup = (id, fields) => request('PATCH', `/admin/cleanup-assignments/${id}/assign`, fields)
/** `decision`: 'approve' | 'reject' | 'request_evidence'. Notes are required unless approving. */
export const adminReviewCompletion = (id, decision, notes) =>
  request('PATCH', `/admin/cleanup-assignments/${id}/review-completion`, { decision, review_notes: notes || null })

// The assigned collector (and staff).
export const myCleanupAssignments = (params) => request('GET', `/cleanup-assignments${query(params)}`, undefined, { withMeta: true })
export const getCleanupAssignment = (id) => request('GET', `/cleanup-assignments/${id}`)
/** `fields`: { status: 'scheduled' | 'in_progress' | 'cancelled', scheduled_at?, reason? }. */
export const setCleanupStatus = (id, fields) => request('PATCH', `/cleanup-assignments/${id}/status`, fields)
export const listCleanupEvidence = (id) => request('GET', `/cleanup-assignments/${id}/evidence`)
/** `type`: 'before' | 'after'. `meta`: { description?, latitude?, longitude?, captured_at? }. */
export function uploadCleanupEvidence(id, type, files, meta = {}) {
  const form = new FormData()
  form.append('image_type', type)
  files.forEach((file) => form.append('images[]', file))
  Object.entries(meta).forEach(([k, v]) => v !== undefined && v !== null && v !== '' && form.append(k, v))
  return request('POST', `/cleanup-assignments/${id}/evidence`, form)
}
export const deleteCleanupEvidence = (id, evidenceId) => request('DELETE', `/cleanup-assignments/${id}/evidence/${evidenceId}`)
export const submitCleanupCompletion = (id, notes) =>
  request('POST', `/cleanup-assignments/${id}/submit-completion`, { completion_notes: notes || null })

// --- Waste collection (STEP 10) ----------------------------------------------

export const listPickupSlots = () => request('GET', '/pickup-time-slots')
/** Slots on a date with remaining places and, when unavailable, why. The booking is checked again on the server. */
export const getSlotAvailability = (date, addressId, ignoreRequestId) =>
  request('GET', `/pickup-time-slots/availability${query({ date, address_id: addressId, ignore_request_id: ignoreRequestId })}`)

// Resident pickups (needs pickups.create).
export const createCollectionRequest = (fields) => request('POST', '/collection-requests', fields)
export const listCollectionRequests = (params) => request('GET', `/collection-requests${query(params)}`, undefined, { withMeta: true })
export const updateCollectionRequest = (id, fields) => request('PUT', `/collection-requests/${id}`, fields)
/** Cancels (the request is kept in the history). */
export const cancelCollectionRequest = (id, reason) => request('DELETE', `/collection-requests/${id}`, reason ? { reason } : undefined)

// History (needs collections.view-own).
export const listCollectionHistory = (params) => request('GET', `/collection-history${query(params)}`, undefined, { withMeta: true })
export const getCollection = (id) => request('GET', `/collections/${id}`)

// Recurring pickups.
export const listRecurringPickups = () => request('GET', '/recurring-pickups')
export const createRecurringPickup = (fields) => request('POST', '/recurring-pickups', fields)
export const updateRecurringPickup = (id, fields) => request('PUT', `/recurring-pickups/${id}`, fields)
export const pauseRecurringPickup = (id) => request('PATCH', `/recurring-pickups/${id}/pause`)
export const resumeRecurringPickup = (id) => request('PATCH', `/recurring-pickups/${id}/resume`)
export const cancelRecurringPickup = (id) => request('DELETE', `/recurring-pickups/${id}`)

// Missed pickups.
export const listMissedPickups = (params) => request('GET', `/missed-pickups${query(params)}`, undefined, { withMeta: true })
export const reportablePickups = () => request('GET', '/missed-pickups/eligible')
/** `fields`: { collection_request_id, reason, description }, `image`: optional File. */
export function reportMissedPickup(fields, image) {
  const form = new FormData()
  Object.entries(fields).forEach(([k, v]) => v != null && v !== '' && form.append(k, v))
  if (image) form.append('image', image)
  return request('POST', '/missed-pickups', form)
}

// Staff (needs pickups.manage). In /admin/collections/{id}, id is the collection request.
export const adminCollectionRequests = (params) => request('GET', `/admin/collection-requests${query(params)}`, undefined, { withMeta: true })
export const adminCollectionRequest = (id) => request('GET', `/admin/collection-requests/${id}`)
export const adminSchedulingStats = () => request('GET', '/admin/collection-scheduling/stats')
export const adminSchedulingCalendar = (params) => request('GET', `/admin/collection-scheduling/calendar${query(params)}`)
/** { collectors (with day/slot load), vehicles, slots, limits } for a date and slot. */
export const adminSchedulingOptions = (params) => request('GET', `/admin/collection-scheduling/options${query(params)}`)
export const adminApproveCollection = (id, notes) => request('PATCH', `/admin/collection-requests/${id}/approve`, { notes: notes || null })
export const adminRejectCollection = (id, reason) => request('PATCH', `/admin/collection-requests/${id}/reject`, { reason })
export const adminScheduleCollection = (id, fields = {}) => request('PATCH', `/admin/collections/${id}/schedule`, fields)
export const adminRescheduleCollection = (id, fields) => request('PATCH', `/admin/collections/${id}/reschedule`, fields)
export const adminAssignCollection = (id, fields) => request('PATCH', `/admin/collections/${id}/assign`, fields)
export const adminSetCollectionStatus = (id, status, notes) => request('PATCH', `/admin/collections/${id}/status`, { status, notes: notes || null })
export const adminCollectionHistory = (params) => request('GET', `/admin/collection-history${query(params)}`, undefined, { withMeta: true })
export const adminTimeSlots = () => request('GET', '/admin/pickup-time-slots')
export const adminCreateTimeSlot = (fields) => request('POST', '/admin/pickup-time-slots', fields)
export const adminUpdateTimeSlot = (id, fields) => request('PUT', `/admin/pickup-time-slots/${id}`, fields)
export const adminMissedPickups = (params) => request('GET', `/admin/missed-pickups${query(params)}`, undefined, { withMeta: true })
export const adminReviewMissedPickup = (id, status, notes) => request('PATCH', `/admin/missed-pickups/${id}/review`, { status, review_notes: notes || null })
export const adminResolveMissedPickup = (id, fields) => request('PATCH', `/admin/missed-pickups/${id}/resolve`, fields)

// Collectors (needs pickups.view-assigned).
export const collectorCollections = (params) => request('GET', `/collector/collections${query(params)}`, undefined, { withMeta: true })
/** `fields`: { status, actual_weight?, actual_quantity?, notes?, failure_reason? }, `proof`: optional File. */
export function updateCollectorCollection(id, fields, proof) {
  if (!proof) return request('PATCH', `/collector/collections/${id}/status`, fields)
  const form = new FormData()
  form.append('_method', 'PATCH')
  Object.entries(fields).forEach(([k, v]) => v != null && v !== '' && form.append(k, v))
  form.append('proof_image', proof)
  return request('POST', `/collector/collections/${id}/status`, form)
}

// --- Collector management (STEP 11) ------------------------------------------

// Staff (needs pickups.manage).
export const adminCollectors = (params) => request('GET', `/admin/collectors${query(params)}`, undefined, { withMeta: true })
export const adminCollectorCandidates = (search) => request('GET', `/admin/collectors/candidates${query({ search })}`)
/** { date, timezone, totals, collectors: [...] } for one service day (Asia/Dhaka). */
export const adminCollectorStats = (date) => request('GET', `/admin/collectors/stats${query({ date })}`)
export const adminRegisterCollector = (fields) => request('POST', '/admin/collectors', fields)
export const adminGetCollector = (id) => request('GET', `/admin/collectors/${id}`)
export const adminUpdateCollector = (id, fields) => request('PUT', `/admin/collectors/${id}`, fields)
/** `decision`: 'verified' | 'rejected' (a note is required to reject). */
export const adminDecideCollector = (id, decision, note) => request('PATCH', `/admin/collectors/${id}/verification`, { decision, note: note || null })
/** Check the proof photo of a collected pickup (`id` = the collection request). */
export const adminVerifyProof = (id, decision, note) => request('PATCH', `/admin/collections/${id}/verify-proof`, { decision, note: note || null })

// The signed-in collector.
export const collectorProfile = () => request('GET', '/collector/profile')
export const updateCollectorProfile = (fields) => request('PUT', '/collector/profile', fields)
export const collectorStats = (date) => request('GET', `/collector/stats${query({ date })}`)
/** Mark collected: `fields` { actual_weight, partial?, failure_reason?, notes?, latitude?, longitude? }, `photo` File (required). */
export function completeCollectorPickup(id, fields, photo) {
  const form = new FormData()
  Object.entries(fields).forEach(([k, v]) => v != null && v !== '' && form.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : v))
  form.append('photo', photo)
  return request('POST', `/collector/collections/${id}/complete`, form)
}

// --- Vehicles (STEP 12) --------------------------------------------------------

/** Send `fields` as multipart when a file is attached (PUT is sent as POST + _method). */
function withFiles(method, path, fields, files = {}) {
  const attached = Object.entries(files).filter(([, f]) => f)
  if (!attached.length) return request(method, path, fields)
  const form = new FormData()
  if (method !== 'POST') form.append('_method', method)
  Object.entries(fields).forEach(([k, v]) => v != null && v !== '' && form.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : v))
  attached.forEach(([k, f]) => form.append(k, f))
  return request('POST', path, form)
}

export const adminVehicles = (params) => request('GET', `/admin/vehicles${query(params)}`, undefined, { withMeta: true })
export const adminVehicleSummary = () => request('GET', '/admin/vehicles/summary')
export const adminVehicleCollectorOptions = () => request('GET', '/admin/vehicles/collector-options')
export const adminVehicle = (id) => request('GET', `/admin/vehicles/${id}`)
export const adminCreateVehicle = (fields, photo) => withFiles('POST', '/admin/vehicles', fields, { photo })
export const adminUpdateVehicle = (id, fields, photo) => withFiles('PUT', `/admin/vehicles/${id}`, fields, { photo })
export const adminVehicleStatus = (id, status) => request('PATCH', `/admin/vehicles/${id}/status`, { status })
export const adminArchiveVehicle = (id) => request('PATCH', `/admin/vehicles/${id}/archive`)
export const adminRestoreVehicle = (id) => request('PATCH', `/admin/vehicles/${id}/restore`)
export const adminRetireVehicle = (id, reason) => request('PATCH', `/admin/vehicles/${id}/retire`, { reason })
export const adminVehicleAvailability = (id, params) => request('GET', `/admin/vehicles/${id}/availability${query(params)}`)
/** 409 with `requires_confirmation` when someone else has it: call again with confirm = true. */
export const adminAssignVehicle = (id, collectorId, notes, confirm = false) => request('POST', `/admin/vehicles/${id}/assign`, { collector_id: collectorId, notes: notes || null, confirm })
export const adminReleaseVehicle = (id, notes) => request('PATCH', `/admin/vehicles/${id}/release`, { notes: notes || null })
export const adminVehicleAssignments = (id) => request('GET', `/admin/vehicles/${id}/assignments`)
export const adminVehicleDocuments = (id) => request('GET', `/admin/vehicles/${id}/documents`)
export const adminAddVehicleDocument = (id, fields, file) => withFiles('POST', `/admin/vehicles/${id}/documents`, fields, { file })
export const adminRenewVehicleDocument = (id, docId, fields, file) => withFiles('POST', `/admin/vehicles/${id}/documents/${docId}/renew`, fields, { file })
export const adminArchiveVehicleDocument = (id, docId) => request('PATCH', `/admin/vehicles/${id}/documents/${docId}/archive`)
export const adminVehicleDocumentLink = (id, docId) => request('GET', `/admin/vehicles/${id}/documents/${docId}/download`)
export const adminVehicleMaintenance = (id, params) => request('GET', `/admin/vehicles/${id}/maintenance${query(params)}`, undefined, { withMeta: true })
export const adminAddMaintenance = (id, fields) => request('POST', `/admin/vehicles/${id}/maintenance`, fields)
export const adminStartMaintenance = (id, recordId, confirm = false) => request('PATCH', `/admin/vehicles/${id}/maintenance/${recordId}/start`, { confirm })
export const adminCompleteMaintenance = (id, recordId, fields) => request('PATCH', `/admin/vehicles/${id}/maintenance/${recordId}/complete`, fields)
export const adminCancelMaintenance = (id, recordId) => request('PATCH', `/admin/vehicles/${id}/maintenance/${recordId}/cancel`)
export const adminVehicleFuelLogs = (id, params) => request('GET', `/admin/vehicles/${id}/fuel-logs${query(params)}`, undefined, { withMeta: true })
export const adminAddFuelLog = (id, fields, receipt) => withFiles('POST', `/admin/vehicles/${id}/fuel-logs`, fields, { receipt })
export const adminVoidFuelLog = (id, logId, reason) => request('PATCH', `/admin/vehicles/${id}/fuel-logs/${logId}/void`, { reason })
export const adminVehicleUsageLogs = (id, params) => request('GET', `/admin/vehicles/${id}/usage-logs${query(params)}`, undefined, { withMeta: true })
export const adminAddUsageLog = (id, fields) => request('POST', `/admin/vehicles/${id}/usage-logs`, fields)
export const adminEndUsageLog = (id, logId, fields) => request('PATCH', `/admin/vehicles/${id}/usage-logs/${logId}/end`, fields)
export const adminVoidUsageLog = (id, logId, reason) => request('PATCH', `/admin/vehicles/${id}/usage-logs/${logId}/void`, { reason })
export const adminVehicleCostReport = (params) => request('GET', `/admin/vehicles/cost-report${query(params)}`)

/** Downloads the cost report CSV with the signed-in token. */
export async function downloadVehicleCostCsv(params) {
  const res = await fetch(`${API_URL}/admin/vehicles/cost-report/csv${query(params)}`, { headers: { Accept: 'text/csv', Authorization: `Bearer ${accessToken}` } })
  if (!res.ok) throw new Error(res.status === 429 ? 'Too many downloads. Please wait a minute.' : 'The CSV could not be created.')
  const blob = await res.blob()
  const name = (res.headers.get('content-disposition') || '').match(/filename="?([^";]+)"?/)?.[1] || 'vehicle-cost-report.csv'
  const url = URL.createObjectURL(blob)
  const a = Object.assign(document.createElement('a'), { href: url, download: name })
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}

// The collector's own vehicle.
export const myVehicle = () => request('GET', '/collector/vehicle')
export const myVehicleLogs = () => request('GET', '/collector/vehicle/logs')
export const addMyFuelLog = (fields, receipt) => withFiles('POST', '/collector/vehicle/fuel-logs', fields, { receipt })
export const correctMyFuelLog = (logId, fields) => request('PATCH', `/collector/vehicle/fuel-logs/${logId}`, fields)
export const startMyTrip = (fields) => request('POST', '/collector/vehicle/trips', fields)
export const endMyTrip = (logId, fields) => request('PATCH', `/collector/vehicle/trips/${logId}/end`, fields)

// --- Collection routes (STEP 13) -------------------------------------------------
// Distances and times are estimates (straight line × road factor), not real roads.

// Staff (needs routes.manage).
export const adminRoutes = (params) => request('GET', `/admin/collection-routes${query(params)}`, undefined, { withMeta: true })
/** Scheduled pickups on `date` (and slot) that are on no active route; `area` filters district / upazila / area. */
export const adminUnroutedPickups = (params) => request('GET', `/admin/collection-routes/unrouted${query(params)}`)
export const adminRoute = (id) => request('GET', `/admin/collection-routes/${id}`)
/** `fields`: { name, service_date, pickup_time_slot_id?, collector_id?, vehicle_id?, start_*, end_*, planned_start_at?, collection_request_ids[] }. */
export const adminCreateRoute = (fields) => request('POST', '/admin/collection-routes', fields)
/** Also { add_request_ids[], remove_stop_ids[] }. */
export const adminUpdateRoute = (id, fields) => request('PUT', `/admin/collection-routes/${id}`, fields)
/** The optimiser's suggestion, not saved: { before, after, improved, stop_ids, stops }. Accept with adminReorderRoute. */
export const adminOptimizeRoute = (id) => request('GET', `/admin/collection-routes/${id}/optimize`)
export const adminReorderRoute = (id, stopIds) => request('PATCH', `/admin/collection-routes/${id}/reorder`, { stop_ids: stopIds })
/** All or nothing: a 422 lists every pickup that failed in err.fields['stops.<id>']. */
export const adminAssignRoute = (id, fields) => request('PATCH', `/admin/collection-routes/${id}/assign`, fields)
export const adminCancelRoute = (id, reason) => request('PATCH', `/admin/collection-routes/${id}/cancel`, { reason })
/** Polled every 20–30 s: status, progress, stop statuses and the collector's live position. */
export const adminRouteLive = (id) => request('GET', `/admin/collection-routes/${id}/live`)
export const adminRouteStatistics = (params) => request('GET', `/admin/collection-routes/statistics${query(params)}`)
export const adminRouteTemplates = () => request('GET', '/admin/collection-routes/templates')
export const adminSaveRouteTemplate = (id, fields) =>
  id ? request('PUT', `/admin/collection-routes/templates/${id}`, fields) : request('POST', '/admin/collection-routes/templates', fields)
/** Makes (or returns) the draft route for `date`; the route has `created`: false when it existed already. */
export const adminGenerateRoute = (id, date) => request('POST', `/admin/collection-routes/templates/${id}/generate`, { date })

// The signed-in collector (needs routes.view-assigned).
export const collectorRoutes = (params) => request('GET', `/collector/routes${query(params)}`, undefined, { withMeta: true })
export const collectorRoute = (id) => request('GET', `/collector/routes/${id}`)
export const startCollectorRoute = (id) => request('PATCH', `/collector/routes/${id}/start`)
/** `action`: on_my_way | arrived | collected | partial | skip. Collected / partial need actual_weight and a photo. */
export function collectorStopAction(routeId, stopId, action, fields = {}, photo = null) {
  const form = new FormData()
  form.append('action', action)
  Object.entries(fields).forEach(([k, v]) => v !== undefined && v !== null && v !== '' && form.append(k, v))
  if (photo) form.append('photo', photo)
  return request('POST', `/collector/routes/${routeId}/stops/${stopId}`, form)
}
/** `reasons`: { [stopId]: reason } for every stop not done. */
export const finishCollectorRoute = (id, reasons = {}) => request('POST', `/collector/routes/${id}/finish`, { reasons })
/** { latitude, longitude, accuracy, recorded_at, consent: true }. Resolves to { stored }. */
export const sendRoutePosition = (id, fields) => request('POST', `/collector/routes/${id}/position`, fields)
export const stopRouteSharing = (id) => request('DELETE', `/collector/routes/${id}/position`)

// Residents: tracking of one own pickup (no position, no route, no other addresses).
export const getPickupTracking = (id) => request('GET', `/collection-requests/${id}/tracking`)

// --- Smart bins (STEP 14) -----------------------------------------------------------
// People enter every value (no sensors). Live changes arrive on the private `smart-bins` channel.

// Staff (needs smart-bins.manage).
/** Filters: search, status, condition, bin_type, waste_category_id, area, needs_emptying, open_problems, archived. */
export const adminSmartBins = (params) => request('GET', `/admin/smart-bins${query(params)}`, undefined, { withMeta: true })
export const adminSmartBinSummary = () => request('GET', '/admin/smart-bins/summary')
export const adminSmartBinMap = (params) => request('GET', `/admin/smart-bins/map${query(params)}`)
/** Warnings for bins within 20 m (never blocks). */
export const adminSmartBinNearbyCheck = (params) => request('GET', `/admin/smart-bins/nearby-check${query(params)}`)
export const adminSmartBin = (id) => request('GET', `/admin/smart-bins/${id}`)
/** Resolves to { data, meta: { warnings? } }. `photo`: a File or null. */
export const adminCreateSmartBin = (fields, photo) => withFilesMeta('POST', '/admin/smart-bins', fields, { photo })
export const adminUpdateSmartBin = (id, fields, photo) => withFilesMeta('PUT', `/admin/smart-bins/${id}`, fields, { photo })
export const adminSmartBinStatus = (id, status) => request('PATCH', `/admin/smart-bins/${id}/status`, { status })
export const adminArchiveSmartBin = (id) => request('PATCH', `/admin/smart-bins/${id}/archive`)
export const adminRestoreSmartBin = (id) => request('PATCH', `/admin/smart-bins/${id}/restore`)
export const adminSmartBinReadings = (id, params) => request('GET', `/admin/smart-bins/${id}/readings${query(params)}`, undefined, { withMeta: true })
export const adminAddSmartBinReading = (id, fields) => request('POST', `/admin/smart-bins/${id}/readings`, fields)
export const adminSmartBinEmptied = (id, note) => request('POST', `/admin/smart-bins/${id}/emptied`, { note: note || null })
export const adminSmartBinOverflows = (id) => request('GET', `/admin/smart-bins/${id}/overflow-events`)
export const adminResolveOverflow = (id, eventId, note) => request('PATCH', `/admin/smart-bins/${id}/overflow-events/${eventId}/resolve`, { note: note || null })
export const adminSmartBinMaintenance = (id) => request('GET', `/admin/smart-bins/${id}/maintenance`)
export const adminScheduleBinMaintenance = (id, fields) => request('POST', `/admin/smart-bins/${id}/maintenance`, fields)
/** `action`: start | complete | cancel. */
export const adminBinMaintenanceAction = (id, jobId, action, fields = {}) => request('PATCH', `/admin/smart-bins/${id}/maintenance/${jobId}/${action}`, fields)
export const adminSmartBinProblems = (id) => request('GET', `/admin/smart-bins/${id}/problem-reports`)
export const adminAllBinProblems = (params) => request('GET', `/admin/smart-bins/problem-reports${query(params)}`, undefined, { withMeta: true })
export const adminBinProblemStatus = (reportId, status, note) => request('PATCH', `/admin/smart-bins/problem-reports/${reportId}/status`, { status, resolution_note: note || null })
export const adminBinProblemToMaintenance = (reportId, fields) => request('POST', `/admin/smart-bins/problem-reports/${reportId}/maintenance`, fields)
/** Downloads the fill-level history CSV (`from`, `to`) with the signed-in token. */
export const downloadSmartBinHistory = (id, params) => downloadCsv(`/admin/smart-bins/${id}/readings/export${query(params)}`, `smart-bin-${id}-history.csv`)

// Collectors (needs smart-bins.update-level).
export const collectorSmartBins = (params) => request('GET', `/collector/smart-bins${query(params)}`, undefined, { withMeta: true })
export const collectorNearbyBins = (params) => request('GET', `/collector/smart-bins/nearby${query(params)}`)
export const collectorSmartBin = (id) => request('GET', `/collector/smart-bins/${id}`)
/** Resolves to { bin, reading, applied } (applied false = an older reading, kept in history only). */
export const recordBinLevel = (id, fields) => request('POST', `/collector/smart-bins/${id}/readings`, fields)
export const markBinEmptied = (id, note) => request('POST', `/collector/smart-bins/${id}/emptied`, { note: note || null })
/** `fields`: { type, description }, `photo`: optional File. Resolves with `created` false when it was already reported. */
export const reportBinProblem = (id, fields, photo) => withFiles('POST', `/collector/smart-bins/${id}/problem-reports`, fields, { photo })
export const staffReportBinProblem = (id, fields, photo) => withFiles('POST', `/admin/smart-bins/${id}/problem-reports`, fields, { photo })

// --- Bin monitoring (STEP 15) --------------------------------------------------
// People and past readings only. Estimates are never readings.

/** A key per update, so a retry after a network failure never saves the level twice. */
export const newUpdateKey = () => (crypto.randomUUID ? crypto.randomUUID() : `k${Date.now().toString(36)}${Math.random().toString(36).slice(2, 12)}`)
/** Inspection checklist { body: 'ok' } → form fields checklist[body]=ok (multipart). */
const flatChecklist = (checklist = {}) => Object.fromEntries(Object.entries(checklist).map(([k, v]) => [`checklist[${k}]`, v]))

// Residents (needs smart-bins.report): public bins and their own reports.
export const publicBins = (params) => request('GET', `/bins${query(params)}`)
export const publicBin = (id) => request('GET', `/bins/${id}`)
export const reportBin = (id, fields, photo) => withFiles('POST', `/bins/${id}/reports`, fields, { photo })
export const myBinReports = (params) => request('GET', `/bin-reports${query(params)}`, undefined, { withMeta: true })
export const myBinReport = (id) => request('GET', `/bin-reports/${id}`)

// Collectors (needs smart-bins.update-level).
export const quickUpdateBins = (params) => request('GET', `/collector/smart-bins/quick${query(params)}`)
export const collectorBinReports = (params) => request('GET', `/collector/bin-reports${query(params)}`)
export const collectorReviewBinReport = (id, action, fields) => request('POST', `/collector/bin-reports/${id}/${action}`, fields)
export const collectorBinInspections = () => request('GET', '/collector/bin-inspections')
export const collectorCompleteInspection = (id, { checklist, ...fields }, photo) =>
  photo ? withFiles('POST', `/collector/bin-inspections/${id}/complete`, { ...fields, ...flatChecklist(checklist) }, { photo }) : request('POST', `/collector/bin-inspections/${id}/complete`, { ...fields, checklist })
export const collectorSkipInspection = (id, reason) => request('POST', `/collector/bin-inspections/${id}/skip`, { reason })

// Staff (needs smart-bins.manage).
export const binMonitoring = (params) => request('GET', `/admin/bin-monitoring${query(params)}`)
export const adminBinReports = (params) => request('GET', `/admin/bin-reports${query(params)}`, undefined, { withMeta: true })
export const adminBinReport = (id) => request('GET', `/admin/bin-reports/${id}`)
export const adminReviewBinReport = (id, action, fields) => request('POST', `/admin/bin-reports/${id}/${action}`, fields)
export const adminBinEstimates = (params) => request('GET', `/admin/bin-estimates${query(params)}`, undefined, { withMeta: true })
export const adminEstimateAccuracy = (params) => request('GET', `/admin/bin-estimates/accuracy${query(params)}`, undefined, { withMeta: true })
export const adminInspectionSchedules = (params) => request('GET', `/admin/bin-inspection-schedules${query(params)}`, undefined, { withMeta: true })
export const adminSetInspectionSchedules = (fields) => request('POST', '/admin/bin-inspection-schedules', fields)
export const adminUpdateInspectionSchedule = (id, fields) => request('PATCH', `/admin/bin-inspection-schedules/${id}`, fields)
export const adminBinInspections = (params) => request('GET', `/admin/bin-inspections${query(params)}`, undefined, { withMeta: true })
export const adminSkipInspection = (id, reason) => request('POST', `/admin/bin-inspections/${id}/skip`, { reason })
export const adminScheduleInspectionCleaning = (id, fields) => request('POST', `/admin/bin-inspections/${id}/cleaning`, fields)

// --- Smart bin alerts and bin collection tasks (STEP 16) ----------------------------

// Staff (needs smart-bins.manage).
export const binAlerts = (params) => request('GET', `/admin/smart-bin-alerts${query(params)}`, undefined, { withMeta: true })
export const binAlertSummary = () => request('GET', '/admin/smart-bin-alerts/summary')
export const acknowledgeBinAlert = (id) => request('PATCH', `/admin/smart-bin-alerts/${id}/acknowledge`)
export const acknowledgeBinAlerts = (ids) => request('POST', '/admin/smart-bin-alerts/acknowledge', { alert_ids: ids })
export const resolveBinAlert = (id, note) => request('PATCH', `/admin/smart-bin-alerts/${id}/resolve`, { resolution_note: note || null })
export const binAlertPreferences = () => request('GET', '/admin/smart-bin-alerts/preferences')
export const saveBinAlertPreferences = (preferences) => request('PUT', '/admin/smart-bin-alerts/preferences', { preferences })
export const adminBinTasks = (params) => request('GET', `/admin/bin-collection-tasks${query(params)}`, undefined, { withMeta: true })
export const adminBinTaskOptions = (params) => request('GET', `/admin/bin-collection-tasks/options${query(params)}`)
export const adminCreateBinTask = (fields) => request('POST', '/admin/bin-collection-tasks', fields)
export const adminApproveBinTask = (id) => request('PATCH', `/admin/bin-collection-tasks/${id}/approve`)
export const adminAssignBinTask = (id, fields) => request('PATCH', `/admin/bin-collection-tasks/${id}/assign`, fields)
export const adminBinTaskToRoute = (id, routeId) => request('POST', `/admin/bin-collection-tasks/${id}/route`, { route_id: routeId })
export const adminCancelBinTask = (id, reason) => request('PATCH', `/admin/bin-collection-tasks/${id}/cancel`, { reason })

// Collectors (needs smart-bins.update-level): only their own tasks.
export const myBinTasks = (params) => request('GET', `/collector/bin-tasks${query(params)}`)
export const startBinTask = (id) => request('POST', `/collector/bin-tasks/${id}/start`)
export const completeBinTask = (id, fields, photo) => withFiles('POST', `/collector/bin-tasks/${id}/complete`, fields, { photo })
export const failBinTask = (id, reason) => request('POST', `/collector/bin-tasks/${id}/fail`, { reason })

function withFilesMeta(method, path, fields, files = {}) {
  const attached = Object.entries(files).filter(([, f]) => f)
  if (!attached.length) return request(method, path, fields, { withMeta: true })
  const form = new FormData()
  if (method !== 'POST') form.append('_method', method)
  Object.entries(fields).forEach(([k, v]) => v != null && v !== '' && form.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : v))
  attached.forEach(([k, f]) => form.append(k, f))
  return request('POST', path, form, { withMeta: true })
}

async function downloadCsv(path, fallbackName) {
  const res = await fetch(`${API_URL}${path}`, { headers: { Accept: 'text/csv', Authorization: `Bearer ${accessToken}` } })
  if (!res.ok) throw new Error(res.status === 429 ? 'Too many downloads. Please wait a minute.' : 'The CSV could not be created.')
  const blob = await res.blob()
  const name = (res.headers.get('content-disposition') || '').match(/filename="?([^";]+)"?/)?.[1] || fallbackName
  const url = URL.createObjectURL(blob)
  const a = Object.assign(document.createElement('a'), { href: url, download: name })
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}

// --- My dashboard pages (own data) ---------------------------------------------

/** Points balance, level, where points came from, and the ledger. Resolves to { data, meta }. */
export const myRewards = (params) => request('GET', `/rewards${query(params)}`, undefined, { withMeta: true })
/** Waste handed over: totals, by category, per day (`days` 7|14|30), per month, entries. Resolves to { data, meta }. */
export const myWaste = (params) => request('GET', `/my-waste${query(params)}`, undefined, { withMeta: true })
/** Activity timeline. `type`: pickup | report | reward. Resolves to { data, meta }. */
export const myActivity = (params) => request('GET', `/activity${query(params)}`, undefined, { withMeta: true })
/** Environmental impact: totals, equivalents, monthly trend, by material, community month. */
export const myImpact = () => request('GET', '/impact')
/** Dashboard figures: this month's impact, points and level, next pickups. */
export const dashboardSummary = () => request('GET', '/dashboard')

// --- Recycling map -----------------------------------------------------------

/** Recycling centres and smart bins (collection points). Bin fill levels then change live over the WebSocket. */
export const mapPoints = () => request('GET', '/map/points')

// --- Notifications -----------------------------------------------------------

/** Resolves to { data, meta: { unread_count, pagination } }. */
export const listNotifications = (params) => request('GET', `/notifications${query(params)}`, undefined, { withMeta: true })
export const markNotificationRead = (id) => request('PATCH', `/notifications/${id}/read`)
export const markAllNotificationsRead = () => request('PATCH', '/notifications/read-all')

// --- Recycling centers (STEP 17) ---------------------------------------------

// Residents and everyone signed in: verified, active centers with public fields only.
export const publicCenters = (params) => request('GET', `/recycling-centers${query(params)}`, undefined, { withMeta: true })
export const publicCenterMap = (params) => request('GET', `/recycling-centers/map${query(params)}`)
export const publicCenter = (id) => request('GET', `/recycling-centers/${id}`)
export const publicCenterReviews = (id, params) => request('GET', `/recycling-centers/${id}/reviews${query(params)}`, undefined, { withMeta: true })
export const createCenterReview = (id, fields) => request('POST', `/recycling-centers/${id}/reviews`, fields)
export const updateCenterReview = (id, reviewId, fields) => request('PUT', `/recycling-centers/${id}/reviews/${reviewId}`, fields)
export const deleteCenterReview = (id, reviewId) => request('DELETE', `/recycling-centers/${id}/reviews/${reviewId}`)

// Recycling Center Managers: only their own centers.
export const myCenters = () => request('GET', '/recycling-center')
export const applyCenter = (fields, files = {}) => withFiles('POST', '/recycling-center', fields, files)
export const myCenter = (id) => request('GET', `/recycling-center/${id}`)
export const updateMyCenter = (id, fields, files = {}) => withFiles('PUT', `/recycling-center/${id}`, fields, files)
export const saveCenterHours = (id, periods) => request('PUT', `/recycling-center/${id}/hours`, { periods })
export const addCenterSpecialHour = (id, fields) => request('POST', `/recycling-center/${id}/special-hours`, fields)
export const deleteCenterSpecialHour = (id, specialId) => request('DELETE', `/recycling-center/${id}/special-hours/${specialId}`)
export const saveCenterMaterials = (id, materials) => request('PUT', `/recycling-center/${id}/materials`, { materials })
export const setCenterStatus = (id, fields) => request('PATCH', `/recycling-center/${id}/status`, fields)
export const centerCapacity = (id) => request('GET', `/recycling-center/${id}/capacity`)
export const centerIncoming = (id) => request('GET', `/recycling-center/${id}/incoming`)
export const centerRecords = (id, params) => request('GET', `/recycling-center/${id}/records${query(params)}`, undefined, { withMeta: true })
export const receiveWaste = (id, fields) => request('POST', `/recycling-center/${id}/records`, fields)
export const moveRecord = (id, recordId, fields) => request('PATCH', `/recycling-center/${id}/records/${recordId}/status`, fields)
export const centerStatistics = (id, params) => request('GET', `/recycling-center/${id}/statistics${query(params)}`)
export const downloadCenterStatistics = (id, params) => downloadCsv(`/recycling-center/${id}/statistics${query({ ...params, format: 'csv' })}`, `center-${id}-records.csv`)
export const centerReviews = (id, params) => request('GET', `/recycling-center/${id}/reviews${query(params)}`, undefined, { withMeta: true })
export const replyToReview = (id, reviewId, reply) => request('POST', `/recycling-center/${id}/reviews/${reviewId}/reply`, { reply })
export const reportReview = (id, reviewId, reason) => request('POST', `/recycling-center/${id}/reviews/${reviewId}/report`, { reason })

// Admins: every center, verification, approvals, archive, moderation and corrections.
export const adminCenters = (params) => request('GET', `/admin/recycling-centers${query(params)}`, undefined, { withMeta: true })
export const adminCenter = (id) => request('GET', `/admin/recycling-centers/${id}`)
export const adminCreateCenter = (fields, files = {}) => withFiles('POST', '/admin/recycling-centers', fields, files)
export const adminUpdateCenter = (id, fields, files = {}) => withFiles('PUT', `/admin/recycling-centers/${id}`, fields, files)
export const adminVerifyCenter = (id) => request('PATCH', `/admin/recycling-centers/${id}/verify`)
export const adminRejectCenter = (id, reason) => request('PATCH', `/admin/recycling-centers/${id}/reject`, { reason })
export const adminCenterManagers = () => request('GET', '/admin/recycling-centers/managers')
export const adminSetCenterManager = (id, managerId) => request('PATCH', `/admin/recycling-centers/${id}/manager`, { manager_id: managerId || null })
export const adminDecideCenterChanges = (id, approve, note) => request('PATCH', `/admin/recycling-centers/${id}/changes`, { approve, note: note || null })
export const adminDecideCenterMaterial = (id, materialId, approve) => request('PATCH', `/admin/recycling-centers/${id}/materials/${materialId}`, { approve })
export const adminArchiveCenter = (id) => request('PATCH', `/admin/recycling-centers/${id}/archive`)
export const adminRestoreCenter = (id) => request('PATCH', `/admin/recycling-centers/${id}/restore`)
export const adminCenterReviews = (params) => request('GET', `/admin/recycling-centers/reviews${query(params)}`, undefined, { withMeta: true })
export const adminHideReview = (reviewId, reason) => request('PATCH', `/admin/recycling-centers/reviews/${reviewId}/hide`, { reason })
export const adminUnhideReview = (reviewId) => request('PATCH', `/admin/recycling-centers/reviews/${reviewId}/unhide`)
export const adminCenterStatistics = (params) => request('GET', `/admin/recycling-centers/statistics${query(params)}`)
export const downloadAdminCenterStatistics = (params) => downloadCsv(`/admin/recycling-centers/statistics${query({ ...params, format: 'csv' })}`, 'recycling-records.csv')
export const adminCorrectRecord = (recordId, fields) => request('PATCH', `/admin/recycling-records/${recordId}/correct`, fields)
/** Records across centers (admins and report viewers all, managers their own). */
export const recyclingRecords = (params) => request('GET', `/recycling-records${query(params)}`, undefined, { withMeta: true })

// --- Recycling submissions (STEP 18) ------------------------------------------

// Residents (recycling.submit): their own submissions only.
export const recyclingMaterials = () => request('GET', '/recycling/materials')
export const suggestRecyclingCenters = (fields) => request('POST', '/recycling/center-suggestions', fields)
export const mySubmissions = (params) => request('GET', `/recycling/submissions${query(params)}`, undefined, { withMeta: true })
export const mySubmission = (id) => request('GET', `/recycling/submissions/${id}`)
export const createSubmission = (fields) => request('POST', '/recycling/submissions', fields)
export const updateSubmission = (id, fields) => request('PUT', `/recycling/submissions/${id}`, fields)
export const sendSubmission = (id) => request('POST', `/recycling/submissions/${id}/submit`)
export const cancelSubmission = (id, reason) => request('POST', `/recycling/submissions/${id}/cancel`, { reason: reason || null })
export const addSubmissionPhoto = (id, itemId, photo) => withFiles('POST', `/recycling/submissions/${id}/items/${itemId}/photos`, {}, { photo })
export const deleteSubmissionPhoto = (id, photoId) => request('DELETE', `/recycling/submissions/${id}/photos/${photoId}`)
export const myRecyclingStats = (params) => request('GET', `/recycling/statistics${query(params)}`)
export const downloadMyRecycling = (params) => downloadCsv(`/recycling/export${query(params)}`, 'my-recycling.csv')

// Center managers: submissions to their own centers.
export const centerSubmissions = (params) => request('GET', `/recycling-center/submissions${query(params)}`, undefined, { withMeta: true })
export const findSubmission = (code) => request('GET', `/recycling-center/submissions/find${query({ code })}`)
export const centerSubmission = (id) => request('GET', `/recycling-center/submissions/${id}`)
export const centerSubmissionGuides = (id) => request('GET', `/recycling-center/submissions/${id}/guides`)
export const acceptSubmission = (id) => request('POST', `/recycling-center/submissions/${id}/accept`)
export const rejectSubmission = (id, reason) => request('POST', `/recycling-center/submissions/${id}/reject`, { reason })
export const receiveSubmission = (id) => request('POST', `/recycling-center/submissions/${id}/receive`)
export const saveSubmissionItems = (id, items, confirm = false) => request('PUT', `/recycling-center/submissions/${id}/items`, { items, confirm })
export const addCenterPhoto = (id, itemId, photo) => withFiles('POST', `/recycling-center/submissions/${id}/items/${itemId}/photos`, {}, { photo })
export const completeSubmission = (id, items, confirm = false) => request('POST', `/recycling-center/submissions/${id}/complete`, { items, confirm })
export const centerSubmissionStats = (params) => request('GET', `/recycling-center/submissions/statistics${query(params)}`)
export const downloadCenterSubmissions = (params) => downloadCsv(`/recycling-center/submissions/statistics${query({ ...params, format: 'csv' })}`, 'center-submissions.csv')

// Admins.
export const adminSubmissions = (params) => request('GET', `/admin/recycling/submissions${query(params)}`, undefined, { withMeta: true })
export const adminSubmission = (id) => request('GET', `/admin/recycling/submissions/${id}`)
export const adminCorrectItem = (itemId, fields) => request('PATCH', `/admin/recycling/items/${itemId}/correct`, fields)
export const adminRecyclingStats = (params) => request('GET', `/admin/recycling/statistics${query(params)}`)
export const downloadAdminRecycling = (params) => downloadCsv(`/admin/recycling/statistics${query({ ...params, format: 'csv' })}`, 'recycling-submissions.csv')
export const adminGradingGuides = () => request('GET', '/admin/recycling/grading-guides')
export const adminSaveGradingGuide = (fields, photo) => withFiles('POST', '/admin/recycling/grading-guides', fields, { photo })
export const adminDisableGradingGuide = (id) => request('DELETE', `/admin/recycling/grading-guides/${id}`)
export const adminGradingAccuracy = () => request('GET', '/admin/recycling/accuracy')

// --- Waste bank (STEP 19) -------------------------------------------------------
// Money is always a decimal string ("40.31"); never turn it into a JS number for sums.

async function downloadFile(path, fallbackName, accept, failMessage) {
  const res = await fetch(`${API_URL}${path}`, { headers: { Accept: accept, Authorization: `Bearer ${accessToken}` } })
  if (!res.ok) throw new Error(res.status === 429 ? 'Too many downloads. Please wait a minute.' : failMessage)
  const blob = await res.blob()
  const name = (res.headers.get('content-disposition') || '').match(/filename="?([^";]+)"?/)?.[1] || fallbackName
  const url = URL.createObjectURL(blob)
  const a = Object.assign(document.createElement('a'), { href: url, download: name })
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}

// Everyone signed in: today's prices, the 30-day chart, the calculator (an estimate).
export const materialPrices = (params) => request('GET', `/material-prices${query(params)}`)
export const materialPriceHistory = (params) => request('GET', `/material-prices/history${query(params)}`)
export const materialPriceEstimate = (params) => request('GET', `/material-prices/estimate${query(params)}`)

// Residents: their own account.
export const myWasteBank = () => request('GET', '/waste-bank')
export const myBankTransactions = (params) => request('GET', `/waste-bank/transactions${query(params)}`, undefined, { withMeta: true })
export const downloadMyBankTransactions = (params) => downloadCsv(`/waste-bank/transactions/export${query(params)}`, 'waste-bank.csv')
export const myDeposits = (params) => request('GET', `/waste-bank/deposits${query(params)}`, undefined, { withMeta: true })
export const myDeposit = (id) => request('GET', `/waste-bank/deposits/${id}`)
export const myRedemptions = (params) => request('GET', `/waste-bank/redemptions${query(params)}`, undefined, { withMeta: true })
export const createRedemption = (fields) => request('POST', '/waste-bank/redemptions', fields)
export const cancelRedemption = (id) => request('POST', `/waste-bank/redemptions/${id}/cancel`)
export const newCashCode = (id) => request('POST', `/waste-bank/redemptions/${id}/cash-code`)
export const myStatements = () => request('GET', '/waste-bank/statements')
export const requestStatement = (month) => request('POST', '/waste-bank/statements', { month })
export const downloadStatement = (id, month) => downloadFile(`/waste-bank/statements/${id}/download`, `EcoCycle-statement-${month}.pdf`, 'application/pdf', 'The statement could not be downloaded.')

// Center managers: cash payouts and price suggestions at their own centers.
export const centerCashPayouts = () => request('GET', '/recycling-center/redemptions')
export const findCashPayout = (code) => request('GET', `/recycling-center/redemptions/find${query({ code })}`)
export const payCashPayout = (id, cashCode) => request('POST', `/recycling-center/redemptions/${id}/pay`, { cash_code: cashCode })
export const myPriceSuggestions = () => request('GET', '/recycling-center/price-suggestions')
export const suggestPrice = (fields) => request('POST', '/recycling-center/price-suggestions', fields)

// Admins: prices.
export const adminPrices = (params) => request('GET', `/admin/material-prices${query(params)}`, undefined, { withMeta: true })
export const adminCreatePrice = (fields) => request('POST', '/admin/material-prices', fields)
export const adminUpdatePrice = (id, fields) => request('PUT', `/admin/material-prices/${id}`, fields)
export const adminPriceSuggestions = () => request('GET', '/admin/material-prices/suggestions')
export const adminApprovePrice = (id, confirm = false) => request('POST', `/admin/material-prices/${id}/approve`, { confirm })
export const adminRejectPrice = (id, reason) => request('POST', `/admin/material-prices/${id}/reject`, { reason })
export const adminCancelPrice = (id, reason) => request('POST', `/admin/material-prices/${id}/cancel`, { reason })
export const adminPricesFromEstimates = () => request('POST', '/admin/material-prices/from-estimates')
export function adminImportPrices(file, { commit = false, confirm = false } = {}) {
  const form = new FormData()
  form.append('file', file)
  form.append('commit', commit ? '1' : '0')
  form.append('confirm', confirm ? '1' : '0')
  return request('POST', '/admin/material-prices/import', form)
}

// Admins: waste bank.
export const adminWasteBank = () => request('GET', '/admin/waste-bank')
export const adminBankAccounts = (params) => request('GET', `/admin/waste-bank/accounts${query(params)}`, undefined, { withMeta: true })
export const adminBankAccount = (id, params) => request('GET', `/admin/waste-bank/accounts/${id}${query(params)}`, undefined, { withMeta: true })
export const adminBankDeposits = (params) => request('GET', `/admin/waste-bank/deposits${query(params)}`, undefined, { withMeta: true })
export const adminBankDeposit = (id) => request('GET', `/admin/waste-bank/deposits/${id}`)
export const adminApproveDeposit = (id) => request('POST', `/admin/waste-bank/deposits/${id}/approve`)
export const adminRejectDeposit = (id, reason) => request('POST', `/admin/waste-bank/deposits/${id}/reject`, { reason })
export const adminRecalculateDeposit = (id) => request('POST', `/admin/waste-bank/deposits/${id}/recalculate`)
export const adminCorrections = (params) => request('GET', `/admin/waste-bank/corrections${query(params)}`, undefined, { withMeta: true })
export const adminApplyCorrection = (id, reason) => request('POST', `/admin/waste-bank/corrections/${id}/apply`, { reason })
export const adminDismissCorrection = (id, reason) => request('POST', `/admin/waste-bank/corrections/${id}/dismiss`, { reason })
export const adminAdjustments = (params) => request('GET', `/admin/waste-bank/adjustments${query(params)}`, undefined, { withMeta: true })
export const adminCreateAdjustment = (bankId, fields) => request('POST', `/admin/waste-bank/accounts/${bankId}/adjustments`, fields)
export const adminApproveAdjustment = (id) => request('POST', `/admin/waste-bank/adjustments/${id}/approve`)
export const adminRejectAdjustment = (id, reason) => request('POST', `/admin/waste-bank/adjustments/${id}/reject`, { reason })
export const adminFreezeAccount = (id, reason) => request('POST', `/admin/waste-bank/accounts/${id}/freeze`, { reason })
export const adminUnfreezeAccount = (id, reason) => request('POST', `/admin/waste-bank/accounts/${id}/unfreeze`, { reason })
export const adminBankCheck = () => request('GET', '/admin/waste-bank/check')
export const adminRunBankCheck = () => request('POST', '/admin/waste-bank/check')
export const adminRedemptions = (params) => request('GET', `/admin/waste-bank/redemptions${query(params)}`, undefined, { withMeta: true })
export const adminRedemption = (id) => request('GET', `/admin/waste-bank/redemptions/${id}`)
export const adminRedemptionReceiver = (id) => request('GET', `/admin/waste-bank/redemptions/${id}/receiver`)
export const adminApproveRedemption = (id) => request('POST', `/admin/waste-bank/redemptions/${id}/approve`)
export const adminRejectRedemption = (id, reason) => request('POST', `/admin/waste-bank/redemptions/${id}/reject`, { reason })
export const adminPayRedemption = (id, referenceNumber) => request('POST', `/admin/waste-bank/redemptions/${id}/pay`, { reference_number: referenceNumber })

// --- Marketplace and reuse board (STEP 20) ------------------------------------------
// Kg and money are decimal strings. Lists never carry an exact place, phone or email.

function marketplaceForm(fields, files = {}) {
  const form = new FormData()
  Object.entries(fields).forEach(([k, v]) => {
    if (v === undefined) return
    if (Array.isArray(v)) v.forEach((x) => form.append(`${k}[]`, x))
    else if (typeof v === 'boolean') form.append(k, v ? '1' : '0')
    else form.append(k, v === null ? '' : v)
  })
  Object.entries(files).forEach(([k, list]) => (list || []).forEach((f) => form.append(`${k}[]`, f)))
  return form
}

export const marketplaceMe = () => request('GET', '/marketplace/me')
export const marketplaceMaterials = () => request('GET', '/marketplace/materials')
export const marketplaceReferencePrice = (params) => request('GET', `/marketplace/reference-price${query(params)}`)
export const marketplaceListings = (params) => request('GET', `/marketplace/listings${query(params)}`, undefined, { withMeta: true })
export const marketplaceListing = (id) => request('GET', `/marketplace/listings/${id}`)
export const myMarketplaceListings = (params) => request('GET', `/marketplace/my-listings${query(params)}`, undefined, { withMeta: true })
export const createMarketplaceListing = (fields, photos = []) => request('POST', '/marketplace/listings', marketplaceForm(fields, { photos }))
export const updateMarketplaceListing = (id, fields) => request('PUT', `/marketplace/listings/${id}`, fields)
export const addMarketplacePhoto = (id, photo) => withFiles('POST', `/marketplace/listings/${id}/photos`, {}, { photo })
export const deleteMarketplacePhoto = (id, photoId) => request('DELETE', `/marketplace/listings/${id}/photos/${photoId}`)
export const marketplaceListingAction = (id, action) => request('POST', `/marketplace/listings/${id}/${action}`)
export const marketplaceOrganization = (id) => request('GET', `/marketplace/organizations/${id}`)
export const blockUser = (id) => request('POST', `/marketplace/blocks/${id}`)
export const unblockUser = (id) => request('DELETE', `/marketplace/blocks/${id}`)
export const reportContent = (type, id, reason, detail) => request('POST', '/marketplace/reports', { type, id, reason, detail: detail || null })
export const appealModeration = (actionId, text) => request('POST', `/marketplace/actions/${actionId}/appeal`, { text })
export const myOrganizations = () => request('GET', '/organizations/verification')
export const applyVerification = (fields, documents = []) => request('POST', '/organizations/verification', marketplaceForm(fields, { documents }))
export const updateOrganization = (id, fields, documents = []) => request('POST', `/organizations/${id}`, marketplaceForm(fields, { documents }))

// Admins: verification and moderation.
export const adminVerifications = (params) => request('GET', `/admin/marketplace/verifications${query(params)}`, undefined, { withMeta: true })
export const adminVerification = (id) => request('GET', `/admin/marketplace/verifications/${id}`)
export const adminApproveVerification = (id, expiresOn) => request('POST', `/admin/marketplace/verifications/${id}/approve`, expiresOn ? { expires_on: expiresOn } : {})
export const adminRejectVerification = (id, reason) => request('POST', `/admin/marketplace/verifications/${id}/reject`, { reason })
export const adminRevokeVerification = (id, reason) => request('POST', `/admin/marketplace/verifications/${id}/revoke`, { reason })
export const adminModerationQueue = (params) => request('GET', `/admin/moderation/queue${query(params)}`)
export const adminModerationItem = (type, id) => request('GET', `/admin/moderation/items/${type}/${id}`)
export const adminModerationDecide = (type, id, fields) => request('POST', `/admin/moderation/items/${type}/${id}/decide`, fields)
export const adminReviewFlag = (id, confirm, note) => request('POST', `/admin/moderation/flags/${id}/review`, { confirm, note: note || null })
export const adminAppeals = (params) => request('GET', `/admin/moderation/appeals${query(params)}`)
export const adminDecideAppeal = (id, overturn, note) => request('POST', `/admin/moderation/appeals/${id}/decide`, { overturn, note })
export const adminModerationWords = (params) => request('GET', `/admin/moderation/words${query(params)}`)
export const adminAddModerationWord = (fields) => request('POST', '/admin/moderation/words', fields)
export const adminUpdateModerationWord = (id, fields) => request('PUT', `/admin/moderation/words/${id}`, fields)
export const adminTestText = (fields) => request('POST', '/admin/moderation/text-check', fields)
export const adminRuleResults = () => request('GET', '/admin/moderation/rules')
