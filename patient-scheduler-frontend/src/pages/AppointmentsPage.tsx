import { useEffect, useMemo, useState } from 'react'
import { CalendarDays, ChevronLeft, ChevronRight, CircleCheck, Clock3, X } from 'lucide-react'
import { api, type Appointment, type Patient } from '../services/api'
import { AppointmentForm } from '../components/appointments/AppointmentForm'
import { AppointmentRow } from '../components/appointments/AppointmentRow'

const colors = ['coral', 'teal', 'blue', 'gold', 'rose', 'mint', 'violet', 'orange']
const viewKey = 'studentist-calendar-view'
const dateKey = 'studentist-calendar-date'

function dateValue(value: string) { const [year, month, day] = value.split('-').map(Number); return new Date(year, month - 1, day) }
function dateString(date: Date) { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}` }
function startOfWeek(date: Date) { const result = new Date(date); result.setDate(result.getDate() - result.getDay()); return result }
function appointmentTitle(appointment: Appointment) { return appointment.tasks?.length ? appointment.tasks.map((task) => task.title).join(', ') : appointment.patient_case.case_type.name }
function appointmentColor(id: number) { return colors[Math.abs(id * 17) % colors.length] }
function formatTime(value: string) { const [hours, minutes] = value.split(':'); const hour = Number(hours); return `${hour % 12 || 12}:${minutes}` }

interface AppointmentsPageProps {
  appointments: Appointment[]
  patients: Patient[]
  isLoading: boolean
  isRefreshing: boolean
  loadError: string | null
  autoOpenForm: boolean
  onAutoOpenHandled: () => void
  onCreated: (appointment: Appointment) => void
  onUpdated: (appointment: Appointment) => void
  onDeleted: (id: number) => void
}

export function AppointmentsPage({ appointments, patients, isLoading, isRefreshing, loadError, autoOpenForm, onAutoOpenHandled, onCreated, onUpdated, onDeleted }: AppointmentsPageProps) {
  const [formOpen, setFormOpen] = useState(autoOpenForm)
  const [view, setView] = useState<'month' | 'week'>(() => (localStorage.getItem(viewKey) as 'month' | 'week') || 'month')
  const [selectedDate, setSelectedDate] = useState(() => dateValue(localStorage.getItem(dateKey) || dateString(new Date())))
  const [selectedAppointment, setSelectedAppointment] = useState<Appointment | null>(null)
  const [draggedAppointmentId, setDraggedAppointmentId] = useState<number | null>(null)
  const [dropDate, setDropDate] = useState<string | null>(null)
  const [isMoving, setIsMoving] = useState(false)
  const [scheduleError, setScheduleError] = useState<string | null>(null)

  useEffect(() => { if (autoOpenForm) onAutoOpenHandled() }, [autoOpenForm, onAutoOpenHandled])
  useEffect(() => { localStorage.setItem(viewKey, view) }, [view])
  useEffect(() => { localStorage.setItem(dateKey, dateString(selectedDate)) }, [selectedDate])

  const isFormOpen = formOpen || autoOpenForm
  const visible = appointments.filter((item) => ['scheduled', 'confirmed', 'completed'].includes(item.status))
  const days = useMemo(() => {
    const first = new Date(selectedDate.getFullYear(), selectedDate.getMonth(), 1)
    const start = view === 'month' ? new Date(first.setDate(1 - first.getDay())) : startOfWeek(selectedDate)
    const count = view === 'month' ? 42 : 7
    return Array.from({ length: count }, (_, index) => {
      const day = new Date(start)
      day.setDate(start.getDate() + index)
      return day
    })
  }, [selectedDate, view])
  const heading = view === 'month'
    ? selectedDate.toLocaleDateString(undefined, { month: 'long', year: 'numeric' })
    : `${days[0].toLocaleDateString(undefined, { month: 'short', day: 'numeric' })} - ${days[6].toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })}`

  function moveDate(amount: number) {
    const next = new Date(selectedDate)
    if (view === 'month') next.setMonth(next.getMonth() + amount)
    else next.setDate(next.getDate() + amount * 7)
    setSelectedDate(next)
  }

  function chooseDate(day: Date) {
    setSelectedDate(day)
    if (view === 'month') setView('week')
  }

  function appointmentsFor(day: Date) {
    return visible.filter((item) => item.appointment_date === dateString(day))
  }

  async function dropAppointment(event: React.DragEvent<HTMLDivElement>, targetDate: string) {
    event.preventDefault()
    setDropDate(null)
    const appointment = appointments.find((item) => item.id === draggedAppointmentId)
    setDraggedAppointmentId(null)
    if (!appointment || appointment.appointment_date === targetDate || isMoving) return

    setScheduleError(null)
    setIsMoving(true)
    try {
      const updated = await api.updateAppointment(appointment.id, {
        task_ids: appointment.tasks.map((task) => task.id),
        appointment_date: targetDate,
        start_time: appointment.start_time,
        end_time: appointment.end_time,
        status: appointment.status,
        notes: appointment.notes,
      })
      onUpdated(updated)
    } catch (error) {
      setScheduleError(error instanceof Error ? error.message : 'Unable to move this appointment.')
    } finally {
      setIsMoving(false)
    }
  }

  return (
    <section className="page-content">
      <div className="welcome-row">
        <div><p className="section-kicker">Clinic schedule</p><h2>Appointments</h2></div>
        <button className="primary-button" onClick={() => setFormOpen((open) => !open)}>
          <CalendarDays size={17} />{isFormOpen ? 'Close form' : 'Schedule appointment'}
        </button>
      </div>
      {loadError && <div className="api-alert" role="alert">{loadError}</div>}
      {scheduleError && <div className="api-alert" role="alert">{scheduleError}</div>}
      {isFormOpen && <AppointmentForm patients={patients} onCreated={(item) => { onCreated(item); setFormOpen(false) }} />}
      <div className="calendar-toolbar">
        <div>
          <p className="section-kicker">
            {isLoading ? 'Loading appointments...' : <>{isRefreshing && <span className="refresh-dot" aria-label="Refreshing appointments" />} {visible.length} tracked appointments</>}
          </p>
          <h3>{heading}</h3>
        </div>
        <div className="calendar-actions">
          <button className="icon-button" onClick={() => moveDate(-1)} aria-label="Previous period"><ChevronLeft size={18} /></button>
          <button className="today-button" onClick={() => setSelectedDate(new Date())}>Today</button>
          <button className="icon-button" onClick={() => moveDate(1)} aria-label="Next period"><ChevronRight size={18} /></button>
          <div className="view-toggle" role="group" aria-label="Calendar view">
            <button className={view === 'month' ? 'active' : ''} onClick={() => setView('month')}>Month</button>
            <button className={view === 'week' ? 'active' : ''} onClick={() => setView('week')}>Week</button>
          </div>
        </div>
      </div>
      <div className={`calendar ${view}-view`}>
        <div className="calendar-weekdays">{['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].map((day) => <span key={day}>{day}</span>)}</div>
        {isLoading ? (
          <div className="calendar-skeleton">{Array.from({ length: view === 'month' ? 14 : 7 }, (_, index) => <span key={index} />)}</div>
        ) : (
          <div className="calendar-grid">
            {days.map((day) => {
              const date = dateString(day)
              const dayAppointments = appointmentsFor(day)
              const isToday = date === dateString(new Date())
              const isOutsideMonth = view === 'month' && day.getMonth() !== selectedDate.getMonth()
              return (
                <div
                  className={`calendar-day ${isToday ? 'today' : ''} ${isOutsideMonth ? 'outside-month' : ''} ${dropDate === date ? 'drop-target' : ''}`}
                  key={date}
                  onClick={() => chooseDate(day)}
                  onDragOver={(event) => {
                    if (draggedAppointmentId !== null) {
                      event.preventDefault()
                      setDropDate(date)
                    }
                  }}
                  onDragLeave={() => setDropDate((current) => current === date ? null : current)}
                  onDrop={(event) => void dropAppointment(event, date)}
                >
                  <span className="day-number">{day.getDate()}</span>
                  {dayAppointments.length ? dayAppointments.map((appointment) => {
                    const canMove = appointment.status === 'scheduled' || appointment.status === 'confirmed'
                    return (
                      <button
                        className={`calendar-event ${appointmentColor(appointment.id)} ${appointment.status === 'completed' ? 'completed' : ''} ${draggedAppointmentId === appointment.id ? 'dragging' : ''}`}
                        key={appointment.id}
                        draggable={canMove && !isMoving}
                        onDragStart={(event) => {
                          event.dataTransfer.effectAllowed = 'move'
                          event.dataTransfer.setData('text/plain', String(appointment.id))
                          setDraggedAppointmentId(appointment.id)
                        }}
                        onDragEnd={() => { setDraggedAppointmentId(null); setDropDate(null) }}
                        onClick={(event) => { event.stopPropagation(); setSelectedAppointment(appointment) }}
                        title={`${canMove ? 'Drag to move. ' : ''}${appointmentTitle(appointment)} at ${formatTime(appointment.start_time)}`}
                        aria-label={`${appointmentTitle(appointment)} at ${formatTime(appointment.start_time)}${canMove ? ', draggable to reschedule' : ''}`}
                      >
                        <span>{formatTime(appointment.start_time)}</span> {appointmentTitle(appointment)}
                      </button>
                    )
                  }) : view === 'week' ? <span className="day-empty">No appointments</span> : null}
                </div>
              )
            })}
          </div>
        )}
      </div>
      <div className="calendar-legend">
        <span><i className="legend-swatch scheduled" />Scheduled</span>
        <span><i className="legend-swatch completed" />Completed</span>
        <span className="legend-note">Click an appointment to edit details. Drag scheduled appointments to another date.</span>
      </div>
      {selectedAppointment && (
        <div className="appointment-modal-backdrop" role="presentation" onClick={() => setSelectedAppointment(null)}>
          <div className="appointment-modal" role="dialog" aria-modal="true" aria-label="Appointment details" onClick={(event) => event.stopPropagation()}>
            <div className="modal-heading">
              <div><p className="section-kicker">Appointment details</p><h3>{selectedAppointment.patient_case.patient.first_name} {selectedAppointment.patient_case.patient.last_name}</h3></div>
              <button className="icon-button" onClick={() => setSelectedAppointment(null)} aria-label="Close appointment details"><X size={18} /></button>
            </div>
            <div className="modal-meta">
              <span><Clock3 size={15} />{selectedAppointment.appointment_date} at {formatTime(selectedAppointment.start_time)}</span>
              <span><CircleCheck size={15} />{selectedAppointment.status}</span>
            </div>
            <AppointmentRow
              appointment={selectedAppointment}
              onUpdated={(updated) => { onUpdated(updated); setSelectedAppointment(updated) }}
              onDeleted={(id) => { onDeleted(id); setSelectedAppointment(null) }}
            />
          </div>
        </div>
      )}
    </section>
  )
}
