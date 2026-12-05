import { render, screen, waitFor, within } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import * as alertsApi from "@/features/alerts/alertsApi"
import * as scheduledFollowUpsApi from "@/features/tracking/scheduledFollowUpsApi"
import * as calendarApi from "@/features/calendar/calendarApi"
import * as notificationsApi from "@/features/notifications/notificationsApi"
import * as spaceApi from "@/features/psychopedagogy-space/psychopedagogySpaceApi"
import type { Alert, AppNotification, CalendarItem, ScheduledFollowUp } from "@/types"
import { DashboardPage } from "./DashboardPage"

vi.mock("@/features/auth/AuthContext", () => ({
  useAuth: () => ({
    user: { id: 4, name: "Mariana López", email: "mariana@e.com", roles: ["teacher"], school: { id: 1, name: "Escuela" } },
  }),
}))

function renderPage() {
  return render(
    <MemoryRouter>
      <DashboardPage />
    </MemoryRouter>,
  )
}

const alert: Alert = {
  id: 10,
  student_id: 5,
  student_name: "Lucía Pereyra",
  subject_id: 2,
  subject_name: "Matemática",
  type: "performance",
  severity: "medium",
  description: "Condición configurada por el colegio: 3 notas seguidas por debajo de 5.",
  condition_met_on: "2026-09-12",
  recipients: ["teacher"],
  outcome: null,
  can: { act: true, resolve: false },
  resolved: false,
  resolved_by_id: null,
  resolved_at: null,
  created_at: "2026-09-12T10:00:00Z",
}

const followUp: ScheduledFollowUp = {
  id: 1,
  student_id: 8,
  student: { id: 8, full_name: "Tomás Silva" },
  description: "Revisar el cuaderno de tareas",
  due_date: "2026-10-30",
  created_by_id: 3,
  assigned_to_id: 4,
  assigned_to: { id: 4, name: "Mariana López", role: "teacher" },
  shared_with: [],
  resolved: false,
  resolved_by_id: null,
  resolved_at: null,
  resolution_note: null,
  is_overdue: false,
  created_at: null,
}

const overdueNotice: AppNotification = {
  id: "n2",
  data: { type: "alert_overdue", alert_id: 10, student_id: 5, due_date: "2026-11-01" },
  created_at: null,
}

const todayClass: CalendarItem = {
  key: "class-1",
  type: "class",
  id: 1,
  date: "2026-11-20",
  time: "08:30",
  end_time: null,
  title: "Matemática",
  detail: null,
  group: { id: 3, name: "5°A" },
  subject: { id: 2, name: "Matemática" },
  place: "Aula 12",
  assessment_type: null,
  can_edit: true,
}

const meetingAction = {
  id: 3,
  description: "Confirmar con Lucía si el tiempo extendido alcanza",
  due_on: "2026-11-27",
  done: false,
  meeting: { sheet_type_name: "Reunión de profesores", held_on: "2026-11-18" },
}

function tab(name: string | RegExp) {
  return screen.getByRole("tab", { name })
}

async function openTab(name: string) {
  await userEvent.click(screen.getByRole("tab", { name: new RegExp(`^${name}`) }))
}

function section(name: string) {
  return screen.getByRole("heading", { level: 2, name }).closest("section") as HTMLElement
}

describe("DashboardPage", () => {
  // Only Date is faked: promises and timers stay real for findBy*.
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["Date"] })
    vi.setSystemTime(new Date(2026, 10, 20, 9, 0))
    vi.spyOn(calendarApi, "fetchCalendar").mockResolvedValue([])
    vi.spyOn(spaceApi, "fetchMyMeetingActions").mockResolvedValue([])
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
  })

  it("shows what there is to do instead of the account card", async () => {
    vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([])

    renderPage()

    expect(screen.getByRole("heading", { level: 1, name: "¿Qué tenés que hacer hoy?" })).toBeInTheDocument()
    expect(screen.getByText("Viernes 20 de noviembre de 2026")).toBeInTheDocument()
    expect(screen.getByText("Hola, Mariana López")).toBeInTheDocument()
    await openTab("Alertas")
    expect(screen.getByRole("heading", { level: 2, name: "Alertas" })).toBeInTheDocument()
    expect(await screen.findByText("No tenés alertas pendientes.")).toBeVisible()
    await openTab("Seguimientos")
    expect(screen.getByRole("heading", { level: 2, name: "Seguimientos" })).toBeInTheDocument()
    expect(await screen.findByText("No tenés seguimientos pendientes.")).toBeVisible()
    expect(screen.queryByText("mariana@e.com")).not.toBeInTheDocument()
    expect(screen.queryByText("Tu cuenta")).not.toBeInTheDocument()
  })

  it("lists the user's alerts with their ways out and their follow-ups with the deadline", async () => {
    vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([alert])
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([followUp])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([])

    renderPage()

    await openTab("Alertas")
    expect(await screen.findByRole("link", { name: "Lucía Pereyra" })).toBeInTheDocument()
    expect(screen.getByRole("heading", { name: "Te toca elegir una salida" })).toBeInTheDocument()
    await openTab("Seguimientos")
    expect(await screen.findByText("Tomás Silva")).toBeVisible()
    expect(screen.getByText(/Plazo:/)).toBeInTheDocument()
  })

  it("puts the notices with the alerts, below them, and keeps only the work with a deadline apart", async () => {
    vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([followUp])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([
      {
        id: "n1",
        data: { type: "follow_up_assigned", follow_up_id: 1, student_id: 8, due_date: "2026-10-30" },
        created_at: null,
      },
    ])

    renderPage()

    await openTab("Alertas")
    const alerts = section("Alertas")
    // No alerts but a notice: the empty line stays and the notice goes below it.
    expect(await within(alerts).findByText("No tenés alertas pendientes.")).toBeInTheDocument()
    const notice = await within(alerts).findByText(/te asignaron un seguimiento de Tomás Silva/i)
    expect(within(alerts).getByRole("heading", { level: 3, name: "Avisos" })).toBeInTheDocument()
    expect(
      within(alerts).getByText("No tenés alertas pendientes.").compareDocumentPosition(notice) &
        Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy()

    await openTab("Seguimientos")
    const followUps = section("Seguimientos")
    expect(within(followUps).getByText("Tomás Silva")).toBeInTheDocument()
    expect(within(followUps).queryByText("Avisos")).not.toBeInTheDocument()
    expect(within(followUps).queryByText(/te asignaron un seguimiento/i)).not.toBeInTheDocument()
  })

  it("loads each list once, and a dismissed notice leaves", async () => {
    vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
    const fetchMine = vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    const fetchNotices = vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([
      {
        id: "n2",
        data: { type: "alert_overdue", alert_id: 10, student_id: 5, due_date: "2026-11-01" },
        created_at: null,
      },
    ])
    vi.spyOn(scheduledFollowUpsApi, "markNotificationRead").mockResolvedValue()
    vi.spyOn(scheduledFollowUpsApi, "fetchUnreadNotificationCount").mockResolvedValue(0)

    renderPage()

    await openTab("Alertas")
    expect(await screen.findByText(/llegó a su fecha sin salida/i)).toBeInTheDocument()
    expect(fetchMine).toHaveBeenCalledTimes(1)
    expect(fetchNotices).toHaveBeenCalledTimes(1)

    await userEvent.click(screen.getByRole("button", { name: "Marcar como leída" }))
    await waitFor(() => expect(screen.queryByText(/llegó a su fecha sin salida/i)).not.toBeInTheDocument())
  })

  it("drops a resolved alert and reloads the follow-ups a way out may have linked", async () => {
    vi.spyOn(alertsApi, "fetchMyAlerts")
      .mockResolvedValueOnce([{ ...alert, can: { act: false, resolve: true } }])
      .mockResolvedValue([])
    vi.spyOn(alertsApi, "resolveAlert").mockResolvedValue({ ...alert, resolved: true })
    const fetchMine = vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([])

    renderPage()

    await openTab("Alertas")
    await userEvent.click(await screen.findByRole("button", { name: "Marcar como resuelta" }))

    expect(await screen.findByText("No tenés alertas pendientes.")).toBeInTheDocument()
    expect(screen.queryByRole("link", { name: "Lucía Pereyra" })).not.toBeInTheDocument()
    await waitFor(() => expect(fetchMine).toHaveBeenCalledTimes(2))
  })

  describe("tabs", () => {
    function emptyInbox() {
      vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([])
    }

    it("starts on «Hoy», one block at a time", async () => {
      emptyInbox()

      renderPage()

      expect(screen.getByRole("tablist")).toBeInTheDocument()
      expect(tab(/^Hoy/)).toHaveAttribute("aria-selected", "true")
      expect(tab(/^Alertas/)).toHaveAttribute("aria-selected", "false")
      expect(screen.getByRole("heading", { level: 2, name: "Hoy en tu calendario" })).toBeVisible()
      expect(await screen.findByText("No tenés alertas pendientes.")).not.toBeVisible()
      expect(screen.queryByRole("heading", { level: 2, name: "Alertas" })).not.toBeInTheDocument()
    })

    it("gives each tab its number: today's dates and tasks, alerts plus notices, follow-ups", async () => {
      vi.spyOn(calendarApi, "fetchCalendar").mockResolvedValue([todayClass, { ...todayClass, key: "class-2", id: 2 }])
      vi.spyOn(spaceApi, "fetchMyMeetingActions").mockResolvedValue([meetingAction])
      vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([alert, { ...alert, id: 11 }])
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([followUp])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([overdueNotice])

      renderPage()

      expect(await screen.findByRole("tab", { name: "Hoy, 3 pendientes" })).toHaveTextContent("3")
      expect(await screen.findByRole("tab", { name: "Alertas, 3 pendientes" })).toHaveTextContent("3")
      expect(await screen.findByRole("tab", { name: "Seguimientos, 1 pendiente" })).toHaveTextContent("1")
    })

    it("shows no number while a block is still loading, not a false 0", () => {
      vi.spyOn(calendarApi, "fetchCalendar").mockReturnValue(new Promise(() => {}))
      vi.spyOn(alertsApi, "fetchMyAlerts").mockReturnValue(new Promise(() => {}))
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockReturnValue(new Promise(() => {}))
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockReturnValue(new Promise(() => {}))

      renderPage()

      expect(tab("Hoy")).toHaveTextContent(/^Hoy$/)
      expect(tab("Alertas")).toHaveTextContent(/^Alertas$/)
      expect(tab("Seguimientos")).toHaveTextContent(/^Seguimientos$/)
    })

    it("marks a tab whose block failed with «!», keeps the error inside and the other numbers", async () => {
      vi.spyOn(alertsApi, "fetchMyAlerts").mockRejectedValue(new Error("boom"))
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([followUp])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([])

      renderPage()

      const alerts = await screen.findByRole("tab", { name: "Alertas, no se pudo cargar" })
      expect(alerts).toHaveTextContent("!")
      expect(await screen.findByRole("tab", { name: "Seguimientos, 1 pendiente" })).toBeInTheDocument()
      expect(await screen.findByRole("tab", { name: "Hoy, 0 pendientes" })).toBeInTheDocument()
      await userEvent.click(alerts)
      expect(screen.getByText("No pudimos cargar tus alertas.")).toBeVisible()
    })

    it("marks «Hoy» with «!» when only one of its sources fails", async () => {
      emptyInbox()
      vi.spyOn(spaceApi, "fetchMyMeetingActions").mockRejectedValue(new Error("boom"))

      renderPage()

      expect(await screen.findByRole("tab", { name: "Hoy, no se pudo cargar" })).toHaveTextContent("!")
    })

    it("never leaves «!» without a message: a failed task block shows the shared notice inside «Hoy», and «Probar de nuevo» reloads only that block", async () => {
      emptyInbox()
      const actions = vi
        .spyOn(spaceApi, "fetchMyMeetingActions")
        .mockRejectedValueOnce(Object.assign(new Error("500"), { isAxiosError: true, response: { status: 500, data: {} } }))
        .mockResolvedValueOnce([])

      renderPage()

      expect(await screen.findByRole("tab", { name: "Hoy, no se pudo cargar" })).toHaveTextContent("!")
      const today = screen.getByRole("tabpanel", { name: /^Hoy/ })
      const notice = await within(today).findByRole("alert")
      expect(notice).toHaveTextContent("Algo falló de nuestro lado.")
      const calendarCalls = vi.mocked(calendarApi.fetchCalendar).mock.calls.length

      await userEvent.click(within(notice).getByRole("button", { name: "Probar de nuevo" }))

      await waitFor(() => expect(screen.queryByRole("alert")).not.toBeInTheDocument())
      expect(actions).toHaveBeenCalledTimes(2)
      expect(vi.mocked(calendarApi.fetchCalendar).mock.calls.length).toBe(calendarCalls)
      expect(await screen.findByRole("tab", { name: "Hoy, 0 pendientes" })).toBeInTheDocument()
    })

    it("never leaves «!» on «Alertas» without a message: a failed load of the notices shows the shared notice, and «Probar de nuevo» loads them again", async () => {
      vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
      const fetchMine = vi
        .spyOn(scheduledFollowUpsApi, "fetchMyFollowUps")
        .mockRejectedValueOnce(Object.assign(new Error("500"), { isAxiosError: true, response: { status: 500, data: {} } }))
        .mockResolvedValueOnce([followUp])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([overdueNotice])

      renderPage()

      expect(await screen.findByRole("tab", { name: "Alertas, no se pudo cargar" })).toHaveTextContent("!")
      await openTab("Alertas")
      const alerts = screen.getByRole("tabpanel", { name: /^Alertas/ })
      const notice = await within(alerts).findByRole("alert")
      expect(notice).toHaveTextContent("Algo falló de nuestro lado.")

      await userEvent.click(within(notice).getByRole("button", { name: "Probar de nuevo" }))

      expect(await screen.findByRole("tab", { name: "Alertas, 1 pendiente" })).toBeInTheDocument()
      expect(within(alerts).queryByRole("alert")).not.toBeInTheDocument()
      expect(fetchMine).toHaveBeenCalledTimes(2)
      expect(await screen.findByRole("tab", { name: "Seguimientos, 1 pendiente" })).toBeInTheDocument()
    })

    it("moves with ‹ › and stops at the first and the last tab", async () => {
      emptyInbox()

      renderPage()

      const previous = screen.getByRole("button", { name: "Pestaña anterior" })
      const next = screen.getByRole("button", { name: "Pestaña siguiente" })
      expect(previous).toBeDisabled()
      expect(next).toBeEnabled()

      await userEvent.click(next)
      expect(tab(/^Alertas/)).toHaveAttribute("aria-selected", "true")
      expect(previous).toBeEnabled()

      await userEvent.click(next)
      expect(tab(/^Seguimientos/)).toHaveAttribute("aria-selected", "true")
      expect(next).toBeDisabled()

      await userEvent.click(previous)
      expect(tab(/^Alertas/)).toHaveAttribute("aria-selected", "true")
    })

    it("moves with the keyboard arrows and stops at the ends", async () => {
      emptyInbox()

      renderPage()

      tab(/^Hoy/).focus()
      await userEvent.keyboard("{ArrowLeft}")
      expect(tab(/^Hoy/)).toHaveAttribute("aria-selected", "true")

      await userEvent.keyboard("{ArrowRight}")
      expect(tab(/^Alertas/)).toHaveAttribute("aria-selected", "true")
      expect(tab(/^Alertas/)).toHaveFocus()

      await userEvent.keyboard("{ArrowRight}")
      await userEvent.keyboard("{ArrowRight}")
      expect(tab(/^Seguimientos/)).toHaveAttribute("aria-selected", "true")

      await userEvent.keyboard("{Home}")
      expect(tab(/^Hoy/)).toHaveAttribute("aria-selected", "true")
      await userEvent.keyboard("{End}")
      expect(tab(/^Seguimientos/)).toHaveAttribute("aria-selected", "true")
      expect(tab(/^Seguimientos/)).toHaveFocus()
    })

    it("lowers the «Alertas» number when an alert is resolved", async () => {
      vi.spyOn(alertsApi, "fetchMyAlerts")
        .mockResolvedValueOnce([{ ...alert, can: { act: false, resolve: true } }])
        .mockResolvedValue([])
      vi.spyOn(alertsApi, "resolveAlert").mockResolvedValue({ ...alert, resolved: true })
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([overdueNotice])

      renderPage()

      await userEvent.click(await screen.findByRole("tab", { name: "Alertas, 2 pendientes" }))
      await userEvent.click(await screen.findByRole("button", { name: "Marcar como resuelta" }))

      expect(await screen.findByRole("tab", { name: "Alertas, 1 pendiente" })).toBeInTheDocument()
      expect(screen.queryByRole("link", { name: "Lucía Pereyra" })).not.toBeInTheDocument()
    })

    it("lowers the «Alertas» number when a notice is marked read", async () => {
      vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([alert])
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([overdueNotice])
      vi.spyOn(scheduledFollowUpsApi, "markNotificationRead").mockResolvedValue()
      vi.spyOn(scheduledFollowUpsApi, "fetchUnreadNotificationCount").mockResolvedValue(0)

      renderPage()

      await userEvent.click(await screen.findByRole("tab", { name: "Alertas, 2 pendientes" }))
      await userEvent.click(screen.getByRole("button", { name: "Marcar como leída" }))

      expect(await screen.findByRole("tab", { name: "Alertas, 1 pendiente" })).toBeInTheDocument()
      expect(screen.queryByText(/llegó a su fecha sin salida/i)).not.toBeInTheDocument()
    })

    it("marks every notice of the block read from the top line and lowers the number", async () => {
      vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([overdueNotice, { ...overdueNotice, id: "n3" }])
      const markAll = vi.spyOn(notificationsApi, "markAllNotificationsRead").mockResolvedValue()
      vi.spyOn(scheduledFollowUpsApi, "fetchUnreadNotificationCount").mockResolvedValue(0)

      renderPage()

      await userEvent.click(await screen.findByRole("tab", { name: "Alertas, 2 pendientes" }))
      expect(screen.getByText("2 avisos sin leer")).toBeVisible()
      await userEvent.click(screen.getByRole("button", { name: "Marcar todas como leídas" }))

      expect(markAll).toHaveBeenCalledTimes(1)
      expect(await screen.findByRole("tab", { name: "Alertas, 0 pendientes" })).toBeInTheDocument()
      expect(screen.queryByText(/llegó a su fecha sin salida/i)).not.toBeInTheDocument()
    })

    it("loads each block once: switching tabs asks for nothing again", async () => {
      const fetchAlerts = vi.spyOn(alertsApi, "fetchMyAlerts").mockResolvedValue([])
      const fetchMine = vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
      vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([])

      renderPage()
      await screen.findByRole("tab", { name: "Alertas, 0 pendientes" })

      await openTab("Alertas")
      await openTab("Seguimientos")
      await openTab("Hoy")

      expect(fetchAlerts).toHaveBeenCalledTimes(1)
      expect(fetchMine).toHaveBeenCalledTimes(1)
      expect(calendarApi.fetchCalendar).toHaveBeenCalledTimes(1)
    })
  })
})
