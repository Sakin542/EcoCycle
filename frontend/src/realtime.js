// WebSocket connection to the Laravel Reverb server (real-time notifications).
//
// The browser opens one WebSocket per signed-in tab and joins the private channel
// `users.{id}`. Joining a private channel is signed by the API
// (POST /broadcasting/auth) with the same Sanctum token the rest of the app uses.
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

const API_URL = import.meta.env.VITE_API_URL?.replace(/\/+$/, '')
const KEY = import.meta.env.VITE_REVERB_APP_KEY

/** True when the app was built with the WebSocket settings (and is not in demo mode). */
export const realtimeEnabled = Boolean(API_URL && KEY)

/** Opens the connection. Returns the Echo instance; call `.disconnect()` to close it. */
export function connectRealtime(token) {
  const scheme = import.meta.env.VITE_REVERB_SCHEME || 'http'
  const port = Number(import.meta.env.VITE_REVERB_PORT || (scheme === 'https' ? 443 : 80))

  return new Echo({
    broadcaster: 'reverb',
    Pusher,
    key: KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST || window.location.hostname,
    wsPort: port,
    wssPort: port,
    forceTLS: scheme === 'https',
    enabledTransports: ['ws', 'wss'],
    // Sign private-channel joins with the API token (no cookies are used).
    authorizer: (channel) => ({
      authorize: (socketId, callback) => {
        fetch(`${API_URL}/broadcasting/auth`, {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${token}` },
          body: JSON.stringify({ socket_id: socketId, channel_name: channel.name }),
        })
          .then(async (res) => (res.ok ? callback(null, await res.json()) : callback(new Error(`Channel sign-in failed (${res.status})`), null)))
          .catch((err) => callback(err, null))
      },
    }),
  })
}
