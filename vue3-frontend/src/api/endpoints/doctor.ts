import { http, resource, type ListFetcher } from '../http'
import type { Paginated, Resource } from '../../types/api'
import type {
  Appointment,
  AppointmentReason,
  AppointmentStatus,
  DoctorDashboard,
  Patient,
  Payment,
  Presence,
  ReportSummary
} from '../../types/models'

export type PatientPayload = Partial<Omit<Patient, 'id' | 'full_name' | 'created_at' | 'account'>> & {
  /** Link the record to this clinic's member account with that email; null unlinks */
  account_email?: string | null
}

export interface AppointmentPayload {
  patient_id: number
  doctor_id?: number | null
  /** Local wall time `YYYY-MM-DD HH:mm:ss`, interpreted in the user's timezone by the API */
  scheduled_at: string
  duration_minutes?: number
  reason: AppointmentReason
  notes?: string | null
  /** Visit fee in minor units of `currency` (0 = not billed) */
  fee_cents?: number
  currency?: string
}

export const patientsApi = resource<Patient, PatientPayload>('/doctor/patients')

export const appointmentsApi = {
  ...resource<Appointment, AppointmentPayload>('/doctor/appointments'),
  /** Doctors: any visit (while online). Everyone else: only their own visits */
  checkIn: (id: number) => http.post<Resource<Appointment>>(`/doctor/appointments/${id}/check-in`).then((r) => r.data),
  undoCheckIn: (id: number) => http.delete<Resource<Appointment>>(`/doctor/appointments/${id}/check-in`).then((r) => r.data),
  cancel: (id: number) => http.post<Resource<Appointment>>(`/doctor/appointments/${id}/cancel`).then((r) => r.data),
  /** The signed-in patient's own visits */
  mine: ((params, options) =>
    http.get<Paginated<Appointment>>('/doctor/my/appointments', params, { signal: options?.signal })) as ListFetcher<Appointment>,
  setStatus: (id: number, status: AppointmentStatus) =>
    http.patch<Resource<Appointment>>(`/doctor/appointments/${id}/status`, { status }).then((r) => r.data),
  /** Start (or resume) the hosted card checkout for the visit fee */
  pay: (id: number, currency?: string | null) =>
    http.post<Resource<Payment>>(`/doctor/appointments/${id}/payments`, currency ? { currency } : {}).then((r) => r.data)
}

export const presenceApi = {
  show: () => http.get<Resource<Presence>>('/doctor/presence').then((r) => r.data),
  online: () => http.post<Resource<Presence>>('/doctor/presence/online').then((r) => r.data),
  heartbeat: () => http.post<Resource<Presence>>('/doctor/presence/heartbeat').then((r) => r.data),
  offline: () => http.post<Resource<Presence>>('/doctor/presence/offline').then((r) => r.data)
}

export const doctorApi = {
  dashboard: () => http.get<Resource<DoctorDashboard>>('/doctor/dashboard').then((r) => r.data),
  reportSummary: (days = 30) => http.get<Resource<ReportSummary>>('/doctor/reports/summary', { days }).then((r) => r.data)
}
