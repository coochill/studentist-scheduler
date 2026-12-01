import { useCallback, useEffect, useState } from 'react'
import { AlertCircle, CalendarDays, CheckCircle2, LoaderCircle, RefreshCw, Unlink } from 'lucide-react'
import { api, type GoogleCalendarConnectionStatus, type GoogleCalendarSyncStatus } from '../../services/api'

const EMPTY_STATUS: GoogleCalendarSyncStatus = {
  total: 0,
  synced: 0,
  failed: 0,
  pending: 0,
  last_synced_at: null,
  failures: [],
}

function formatDate(value: string | null) {
  if (!value) return 'Not synchronized yet'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? 'Not synchronized yet' : date.toLocaleString()
}

function readCallbackMessage(): string | null {
  const params = new URLSearchParams(window.location.search)
  const result = params.get('google_calendar')
  if (!result) return null

  const messages: Record<string, string> = {
    connected: 'Google Calendar is connected.',
    denied: 'Google authorization was cancelled. No SchedPx data was changed.',
    invalid_state: 'The Google authorization link expired or was invalid. Try connecting again.',
    authorization_failed: 'Google could not complete authorization. Try again.',
    missing_refresh_token: 'Google did not provide offline access. Reconnect and approve access.',
  }

  return messages[result] ?? 'Google Calendar connection did not complete.'
}

function clearCallbackMessage() {
  const params = new URLSearchParams(window.location.search)
  if (!params.has('google_calendar')) return

  params.delete('google_calendar')
  const query = params.toString()
  window.history.replaceState(window.history.state, '', `${window.location.pathname}${query ? `?${query}` : ''}${window.location.hash}`)
}

export function GoogleCalendarSettings() {
  const [connection, setConnection] = useState<GoogleCalendarConnectionStatus | null>(null)
  const [syncStatus, setSyncStatus] = useState<GoogleCalendarSyncStatus>(EMPTY_STATUS)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState<'connect' | 'disconnect' | 'sync' | 'retry' | null>(null)
  const [syncCursor, setSyncCursor] = useState<number | null>(null)
  const [retryCursor, setRetryCursor] = useState<number | null>(null)
  const [message, setMessage] = useState<string | null>(readCallbackMessage)
  const [error, setError] = useState<string | null>(null)

  const refresh = useCallback(async () => {
    const [connectionStatus, currentSyncStatus] = await Promise.all([
      api.getGoogleCalendarStatus(),
      api.getGoogleCalendarSyncStatus(),
    ])
    setConnection(connectionStatus)
    setSyncStatus(currentSyncStatus)
  }, [])

  useEffect(() => {
    clearCallbackMessage()
    let active = true

    Promise.all([
      api.getGoogleCalendarStatus(),
      api.getGoogleCalendarSyncStatus(),
    ])
      .then(([connectionStatus, currentSyncStatus]) => {
        if (!active) return
        setConnection(connectionStatus)
        setSyncStatus(currentSyncStatus)
      })
      .catch(() => {
        if (active) setError('Unable to load Google Calendar settings. Please try again.')
      })
      .finally(() => {
        if (active) setLoading(false)
      })

    return () => {
      active = false
    }
  }, [])

  async function connect() {
    setBusy('connect')
    setError(null)
    try {
      const { authorization_url } = await api.connectGoogleCalendar()
      window.location.assign(authorization_url)
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Unable to start Google authorization.')
      setBusy(null)
    }
  }

  async function disconnect() {
    if (!window.confirm('Disconnect Google Calendar? Future appointment changes will no longer sync.')) return
    setBusy('disconnect')
    setError(null)
    setMessage(null)
    try {
      await api.disconnectGoogleCalendar()
      setSyncCursor(null)
      setRetryCursor(null)
      await refresh()
      setMessage('Google Calendar disconnected. SchedPx appointments are unchanged.')
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Unable to disconnect Google Calendar.')
    } finally {
      setBusy(null)
    }
  }

  async function syncAppointments() {
    setBusy('sync')
    setError(null)
    setMessage(null)
    try {
      const result = await api.syncGoogleCalendar(syncCursor ?? undefined)
      setSyncCursor(result.has_more ? result.next_after_appointment_id ?? null : null)
      await refresh()
      setMessage(
        result.failed
          ? `${result.synced} appointment${result.synced === 1 ? '' : 's'} synced; ${result.failed} need attention.`
          : `${result.synced} appointment${result.synced === 1 ? '' : 's'} synced successfully.`,
      )
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Unable to synchronize appointments.')
    } finally {
      setBusy(null)
    }
  }

  async function retryFailed() {
    setBusy('retry')
    setError(null)
    setMessage(null)
    try {
      const result = await api.retryGoogleCalendarSync(retryCursor ?? undefined)
      setRetryCursor(result.has_more ? result.next_after_mapping_id ?? null : null)
      await refresh()
      setMessage(
        result.failed
          ? `${result.synced} retry succeeded; ${result.failed} still need attention.`
          : `${result.synced} failed synchronization${result.synced === 1 ? '' : 's'} retried successfully.`,
      )
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : 'Unable to retry failed synchronizations.')
    } finally {
      setBusy(null)
    }
  }

  return (
    <section className="google-calendar-settings" aria-labelledby="google-calendar-heading">
      <div className="google-calendar-heading">
        <div className="google-calendar-icon" aria-hidden="true"><CalendarDays size={20} /></div>
        <div>
          <p className="section-kicker">Calendar integration</p>
          <h3 id="google-calendar-heading">Google Calendar</h3>
          <p>One-way sync from SchedPx. Calendar changes never update patient appointments.</p>
        </div>
      </div>

      {error && <div className="api-alert" role="alert">{error}</div>}
      {message && <div className="google-calendar-message" role="status">{message}</div>}

      {loading ? (
        <p className="google-calendar-loading"><LoaderCircle size={16} className="google-calendar-spinner" /> Loading connection status…</p>
      ) : (
        <>
          <div className="google-calendar-connection">
            <div className={`google-calendar-indicator ${connection?.connected ? 'is-connected' : ''}`} aria-hidden="true">
              {connection?.connected ? <CheckCircle2 size={18} /> : <AlertCircle size={18} />}
            </div>
            <div className="google-calendar-account">
              <strong>{connection?.connected ? 'Connected' : 'Not connected'}</strong>
              <span>{connection?.connected ? connection.email || 'Google account connected' : 'Connect an account to sync appointments.'}</span>
            </div>
            {connection?.connected ? (
              <button className="danger-button google-calendar-disconnect" onClick={() => void disconnect()} disabled={busy !== null}>
                {busy === 'disconnect' ? <LoaderCircle size={15} className="google-calendar-spinner" /> : <Unlink size={15} />}
                Disconnect
              </button>
            ) : (
              <button className="primary-button google-calendar-connect" onClick={() => void connect()} disabled={busy !== null}>
                {busy === 'connect' ? <LoaderCircle size={16} className="google-calendar-spinner" /> : <CalendarDays size={16} />}
                Connect Google Calendar
              </button>
            )}
          </div>

          <div className="google-calendar-privacy">
            <strong>Patient privacy</strong>
            <span>Events use the title “SchedPx Appointment” and include only appointment time. Patient names, notes, and clinical details stay in SchedPx.</span>
          </div>

          <div className="google-calendar-sync">
            <div className="google-calendar-sync-copy">
              <strong>Synchronization</strong>
              <span>Last successful sync: {formatDate(syncStatus.last_synced_at)}</span>
              <span>{syncStatus.synced} synced · {syncStatus.pending} pending · {syncStatus.failed} failed</span>
            </div>
            {connection?.connected && (
              <div className="google-calendar-actions">
                <button className="primary-button" onClick={() => void syncAppointments()} disabled={busy !== null}>
                  {busy === 'sync' ? <LoaderCircle size={16} className="google-calendar-spinner" /> : <RefreshCw size={16} />}
                  {syncCursor ? 'Sync next batch' : 'Sync appointments'}
                </button>
                {syncStatus.failed > 0 && (
                  <button className="text-button" onClick={() => void retryFailed()} disabled={busy !== null}>
                    {busy === 'retry' ? <LoaderCircle size={16} className="google-calendar-spinner" /> : <RefreshCw size={15} />}
                    {retryCursor ? 'Retry next batch' : 'Retry failed'}
                  </button>
                )}
              </div>
            )}
          </div>

          {syncStatus.failures.length > 0 && (
            <div className="google-calendar-failures" aria-label="Recent synchronization failures">
              <strong>Needs attention</strong>
              <ul>
                {syncStatus.failures.map((failure) => (
                  <li key={`${failure.appointment_id}-${failure.error}`}>
                    Appointment {failure.appointment_id}: {failure.error || 'Synchronization failed. Retry later.'}
                  </li>
                ))}
              </ul>
              {syncStatus.failed > syncStatus.failures.length && (
                <span>Showing the latest {syncStatus.failures.length} of {syncStatus.failed} failures.</span>
              )}
            </div>
          )}
        </>
      )}
    </section>
  )
}
