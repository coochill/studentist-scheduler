import { useState } from 'react'
import { api, type Appointment } from '../../services/api'

function appointmentTaskSummary(appointment: Appointment) {
  return appointment.tasks?.length ? appointment.tasks.map((task) => task.title).join(', ') : appointment.patient_case.case_type.name
}

export function AppointmentRow({ appointment, onUpdated, onDeleted }: { appointment: Appointment; onUpdated?: (appointment: Appointment) => void; onDeleted?: (id: number) => void }) {
  const [editing, setEditing] = useState(false)
  const [date, setDate] = useState(appointment.appointment_date)
  const [startTime, setStartTime] = useState(appointment.start_time.slice(0, 5))
  const [endTime, setEndTime] = useState(appointment.end_time.slice(0, 5))
  const [status, setStatus] = useState(appointment.status)
  const [notes, setNotes] = useState(appointment.notes || '')
  const [error, setError] = useState<string | null>(null)
  const [saved, setSaved] = useState(false)
  const [isSaving, setIsSaving] = useState(false)
  const [isDeleting, setIsDeleting] = useState(false)
  const [hours, minutes] = appointment.start_time.split(':')
  const hour = Number(hours)
  const patient = appointment.patient_case.patient

  async function save() {
    setError(null)
    setSaved(false)
    if (!date || !startTime || !endTime || endTime <= startTime) {
      setError('Enter a date and a valid time range. End time must be later than start time.')
      return
    }
    setIsSaving(true)
    try {
      const updated = await api.updateAppointment(appointment.id, {
        task_ids: appointment.tasks.map((task) => task.id),
        appointment_date: date,
        start_time: startTime,
        end_time: endTime,
        status,
        notes: notes || null,
      })
      onUpdated?.(updated)
      setEditing(false)
      setSaved(true)
    } catch (saveError) {
      setError(saveError instanceof Error ? saveError.message : 'Unable to update this appointment.')
    } finally {
      setIsSaving(false)
    }
  }

  async function remove() {
    if (!window.confirm('Delete this appointment?')) return
    setError(null)
    setIsDeleting(true)
    try {
      await api.deleteAppointment(appointment.id)
      onDeleted?.(appointment.id)
    } catch (deleteError) {
      setError(deleteError instanceof Error ? deleteError.message : 'Unable to delete this appointment.')
    } finally {
      setIsDeleting(false)
    }
  }

  function startEditing() {
    setDate(appointment.appointment_date)
    setStartTime(appointment.start_time.slice(0, 5))
    setEndTime(appointment.end_time.slice(0, 5))
    setStatus(appointment.status)
    setNotes(appointment.notes || '')
    setSaved(false)
    setEditing(true)
  }

  return (
    <div className="appointment-row">
      <div className="appointment-time"><strong>{`${hour % 12 || 12}:${minutes}`}</strong><span>{hour >= 12 ? 'PM' : 'AM'}</span></div>
      <div className="appointment-info"><strong>{patient.first_name} {patient.last_name}</strong><span>{appointmentTaskSummary(appointment)}</span></div>
      {editing ? (
        <div className="appointment-edit-fields">
          <label>Date<input required type="date" value={date} onChange={(event) => setDate(event.target.value)} /></label>
          <label>Start<input required type="time" value={startTime} onChange={(event) => setStartTime(event.target.value)} /></label>
          <label>End<input required type="time" value={endTime} onChange={(event) => setEndTime(event.target.value)} /></label>
          <select aria-label="Appointment status" value={status} onChange={(event) => setStatus(event.target.value)}>
            <option value="scheduled">Scheduled</option><option value="confirmed">Confirmed</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option>
          </select>
          <input aria-label="Appointment notes" value={notes} onChange={(event) => setNotes(event.target.value)} placeholder="Notes" />
          <button className="text-button" disabled={isSaving} onClick={() => void save()}>{isSaving ? 'Saving...' : 'Save changes'}</button>
          <button className="text-button" disabled={isSaving} onClick={() => { setEditing(false); setError(null) }}>Cancel</button>
        </div>
      ) : (
        <>
          <span className={`status ${appointment.status}`}>{appointment.status.charAt(0).toUpperCase() + appointment.status.slice(1)}</span>
          <div className="case-actions">
            <button className="text-button" disabled={isDeleting} onClick={startEditing}>Edit</button>
            <button className="danger-button" disabled={isDeleting} onClick={() => void remove()}>{isDeleting ? 'Deleting...' : 'Delete'}</button>
          </div>
        </>
      )}
      {error && <small className="error-text" role="alert">{error}</small>}
      {saved && <small className="success-text" role="status">Appointment updated.</small>}
    </div>
  )
}
