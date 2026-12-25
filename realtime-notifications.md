# Real-time notifications (WebSockets)

EcoCycle pushes in-app notifications to the browser the moment they are saved. It uses
[Laravel Reverb](https://laravel.com/docs/reverb), a WebSocket server that speaks the Pusher
protocol, and [Laravel Echo](https://github.com/laravel/echo) with `pusher-js` in the React app.

## What users see

- A **bell** in the top bar with the live unread count. Clicking it opens the latest 10
  notifications, a "Mark all read" button and a link to all of them. Clicking a notification
  marks it read and opens its page.
- A **toast** when a new notification arrives.
- The **Notifications** item in the sidebar shows the same count and opens
  `/dashboard/notifications`, the full list with an "Unread only" filter.
- Reading in one tab or on one device updates the count everywhere else.
- The bell shows the connection: **Live**, **Connecting…**, or **Offline: checking every minute**.

## How it works

```text
service creates a Notification row (user_notifications)
  └─ Notification::created → NotificationBroadcaster (after the DB transaction commits)
       └─ broadcast NotificationCreated → Reverb (reverb:8080 in Docker)
            └─ WebSocket → every open tab of that user, channel private-users.{id}
                 └─ NotificationsProvider: add to the list, update the count, show a toast
```

- **One hook for every notification.** The `created` event on the `Notification` model
  broadcasts it, so every part of the app that saves one is covered: reports, cleanup,
  collection, collectors and proof checks. Nothing else needs to change.
- **Private channels.** A user can only join `users.{their id}`, and only while the account is
  active. The browser signs the join with its Sanctum token through
  `POST /api/v1/broadcasting/auth`; no cookies are used.
- **After commit only.** If a transaction rolls back, nothing is announced.
- **Sent at once, not queued.** Events use `ShouldBroadcastNow`, so live updates work without a
  queue worker. Email is still queued as before.
- **Never breaks a request.** If Reverb is down, the error is logged (`rescue`) and the
  notification is still saved. The client gives up after a 1-second connect timeout.
- **Nothing is missed.** While the WebSocket is down, the app fetches the list every 60
  seconds and when the tab becomes visible. It fetches again as soon as the connection is back.

## Running it

Docker (recommended): the `reverb` service starts with the rest.

```bash
docker compose up -d --build     # --build once: the image now includes the pcntl extension
```

| Where | Address |
| --- | --- |
| Browser → Reverb | `ws://127.0.0.1:8085` |
| Backend and queue containers → Reverb | `http://reverb:8080` (set in `docker-compose.yml`) |

Laravel on the host instead: `php artisan reverb:start --port=8085` in `backend/`.

After you change a `VITE_*` value, restart `npm run dev`.

## Configuration

`backend/.env`:

| Variable | Example | Notes |
| --- | --- | --- |
| `BROADCAST_CONNECTION` | `reverb` | `log` or `null` turns live updates off (the app falls back to polling) |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | random | Generate your own. Keep the secret out of git |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | `127.0.0.1`, `8085`, `http` | Where Laravel publishes to. Docker overrides them to `reverb`, `8080` |
| `FRONTEND_URLS` | `http://localhost:5173,…` | Also the WebSocket origin allow-list (host names) |

`frontend/.env`:

| Variable | Example |
| --- | --- |
| `VITE_REVERB_APP_KEY` | same as `REVERB_APP_KEY` (the key is public; the secret never goes to the browser) |
| `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` | `127.0.0.1`, `8085`, `http` |

### Production

- Serve Reverb behind TLS (`wss://`) with `REVERB_SCHEME=https` and `VITE_REVERB_SCHEME=https`.
- Set `FRONTEND_URLS` to the real site.
- Run Reverb under a process manager (Supervisor or systemd), and raise the open-file limit
  for many connections.
- For more than one Reverb server, turn on `REVERB_SCALING_ENABLED` with Redis.

## Events

| Event (`broadcastAs`) | Channel | Payload |
| --- | --- | --- |
| `notification.created` | `private-users.{id}` | `notification` (same shape as `GET /notifications`) and `unread_count` |
| `notifications.read` | `private-users.{id}` | `ids` (`null` = all) and `unread_count` |

Notifications carry `data.path`, the page in the React app to open.

## Live recycling map

The same WebSocket connection also drives the dashboard's recycling map (the small card and
`/dashboard/recycling-map`):

- Real OpenStreetMap tiles. The places come from `GET /api/v1/map/points`: recycling centres and smart bins.
- Your position comes from the browser (`watchPosition`) and follows you as you move.
  Distances and the nearest place are recalculated each time; the map zooms to you and the
  three nearest places once your position arrives.
- When a bin sends a reading (`SmartBin::recordReading`), `SmartBinUpdated` goes out on the public
  channel `recycling-map`, and every open map changes that bin's fill level and colour at once.
  Colours: green below 70%, amber below 90%, red from 90%.
- The places are reloaded every 2 minutes in case an update was missed.
- If location is blocked, the map still shows every place and asks for location access to show distances.
- "Get Directions" opens OpenStreetMap directions from your position.

## Live pages

The same connection keeps other pages up to date without a reload. Pages only get a signal and
then fetch again through the API, so every permission and privacy rule still applies.

| Channel | Who can join | Event | Used by |
| --- | --- | --- | --- |
| `live.pickups` | `pickups.manage` | `record.changed` `{ topic, id }` | Pickup assignments, scheduling, collection records, collectors |
| `live.waste-reports` | `waste-reports.manage` or `waste-reports.verify` | `record.changed` | Review reports, verify reports (also when the AI analysis finishes) |
| `live.cleanups` | `cleanups.manage` | `record.changed` | Cleanup assignments |
| `live.collectors` | `pickups.manage` | `record.changed` | Collectors |
| `collection-routes` | `routes.manage` | `route.changed` (progress, stops, live position) | Routes list and route page |
| `smart-bins` | `smart-bins.manage` or `smart-bins.update-level` | `smart-bin.changed` (small snapshot) | Smart bins (admin and collector), bin monitoring dashboard, quick update, report checks, inspections (STEP 15) |
| `live.bin-reports` | `smart-bins.manage` | `record.changed` | Resident bin reports (STEP 15) |
| `live.public-bins` | `smart-bins.report` | `record.changed` (no level) | Residents' bin map (STEP 15) |
| `smart-bins` (parts `alert`, `task`) | `smart-bins.manage` or `smart-bins.update-level` | `smart-bin.changed` | Bin alerts, bin tasks, the sidebar alert count, bin stops, collectors' bin tasks (STEP 16) |
| `vehicles` | `vehicles.view` | `vehicle.changed` | Vehicles |
| `live.recycling-submissions` | `recycling-centers.manage` | `record.changed` | Admin recycling (STEP 18) |
| `live.waste-bank` | `waste-bank.manage` | `record.changed` (`waste-bank`, account id; no amounts) | Admin waste bank (STEP 19) |
| `live.material-prices` | `profile.manage` (everyone signed in) | `record.changed` | Price list, price admin, suggestions (STEP 19) |
| `users.{id}` | that user | `record.changed` for their own pickups, reports, bin reports (STEP 15) and assigned cleanups; `route.changed` for a collector's own route; `pickup.tracking` for a resident's tracking card | Residents' and collectors' own pages |

`App\Services\LiveRecords` (pickups, reports, cleanups, collectors), `RouteBroadcaster` and
`SmartBinBroadcaster` collect the changes of one request and push once per record after the
transaction commits, never for a rolled-back change. If the WebSocket server is down, nothing
fails: pages update on reload (and the route pages fall back to polling every 25 s). In the
frontend, `useLiveVersion(topics)` in `src/live.js` gives pages a number to put in their fetch's
dependencies.

## Code

| File | Role |
| --- | --- |
| `backend/app/Events/NotificationCreated.php`, `NotificationsRead.php` | The broadcast events |
| `backend/app/Services/NotificationBroadcaster.php` | Sends after commit and never throws |
| `backend/app/Models/Notification.php` | `created` hook, `present()` shape |
| `backend/routes/channels.php` | Who may join `users.{id}` and the live channels |
| `backend/bootstrap/app.php` | `POST /api/v1/broadcasting/auth` with `auth:sanctum` and `active` |
| `backend/config/broadcasting.php`, `config/reverb.php` | Connection, timeouts, allowed origins |
| `frontend/src/realtime.js` | Echo connection with token-signed private channels |
| `frontend/src/notifications.jsx` | State, live listeners, polling fallback, mark read |
| `frontend/src/components/dashboard/NotificationBell.jsx` | Bell and dropdown |
| `frontend/src/pages/Notifications.jsx` | `/dashboard/notifications` |

## Testing

```bash
cd backend && php artisan test --filter=RealtimeNotificationTest
```

The tests cover:

- the push to the right channel with the right payload;
- nothing sent on a rollback;
- read events for one notification and for all, with nothing sent when nothing changed;
- channel sign-in for the owner (`200`), another user (`403`), a guest (`401`) and a suspended account (`403`);
- a down Reverb server not breaking the request.

## Recycling submissions (STEP 18)

A submission, its materials, photos and **AI photo checks** push `record.changed`
(`recycling-submissions`, id) after commit: to the resident and the center manager on their own
`users.{id}` channel and to admins on `live.recycling-submissions`. When the vision job finishes a
photo, the counter screen shows the check and any grade suggestion without a reload. When a pickup is
collected, managers' Incoming lists update too. In-app messages (accepted, rejected, received,
completed, expired, and the reminder the day before a drop-off) are sent once each.

## Waste bank (STEP 19)

Every waste bank account, ledger entry, deposit, correction, payout and statement change pushes
`record.changed` (`waste-bank`, account id) after commit: to the owner on `users.{id}`, to admins on
`live.waste-bank`, and for a cash payout to the manager of its center on their `users.{id}`. Prices push
`record.changed` (`material-prices`, id) on `live.material-prices`. The payload never carries an amount or
receiver details; pages fetch again through the API. Pages also fetch again after the user's own actions,
so they stay right when the WebSocket server is down.

In-app messages, each sent once (dedupe key per record and event): deposit credited, deposit waiting
(price or review), correction applied or waiting, payout approved, paid, rejected or expired, statement
ready; for admins: missing price, deposit to review, waiting correction, second approval needed, ledger
check differences, price suggestion; for managers: their price suggestion approved or rejected. The only
email is "payout paid", without wallet or bank details. Seeding sends none (`WasteBankNotifier::quietly`).
