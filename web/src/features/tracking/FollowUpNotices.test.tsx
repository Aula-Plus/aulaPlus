import { render, screen, waitFor } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import * as notificationsApi from "@/features/notifications/notificationsApi"
import type { AppNotification } from "@/types"
import { FollowUpNotices } from "./FollowUpNotices"
import * as scheduledFollowUpsApi from "./scheduledFollowUpsApi"
import { refreshUnreadNoticeCount, resetUnreadNoticeCount } from "./unreadNotices"
import { useFollowUpsInbox } from "./useFollowUpsInbox"

function notice(id: string): AppNotification {
  return {
    id,
    data: { type: "alert_overdue", alert_id: 10, student_id: 5, due_date: "2026-11-01" },
    created_at: null,
  }
}

function Harness() {
  const inbox = useFollowUpsInbox()
  return <FollowUpNotices inbox={inbox} showError showMarkAll />
}

function renderNotices() {
  return render(
    <MemoryRouter>
      <Harness />
    </MemoryRouter>,
  )
}

describe("FollowUpNotices in the Inicio", () => {
  afterEach(() => {
    resetUnreadNoticeCount()
    vi.restoreAllMocks()
  })

  it("says how many notices are unread above the list", async () => {
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([notice("n1"), notice("n2")])

    renderNotices()

    expect(await screen.findByText("2 avisos sin leer")).toBeInTheDocument()
    expect(screen.getByRole("button", { name: "Marcar todas como leídas" })).toBeInTheDocument()
  })

  it("uses the singular for one notice", async () => {
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([notice("n1")])

    renderNotices()

    expect(await screen.findByText("1 aviso sin leer")).toBeInTheDocument()
  })

  it("says «50+» when the server's list hits its cap", async () => {
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue(
      Array.from({ length: scheduledFollowUpsApi.NOTIFICATIONS_LIST_LIMIT }, (_, index) => notice(`n${index}`)),
    )

    renderNotices()

    expect(await screen.findByText("50+ avisos sin leer")).toBeInTheDocument()
  })

  it("marks all of them read: calls read-all, empties the list and refreshes the sidebar count", async () => {
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([notice("n1"), notice("n2")])
    const markAll = vi.spyOn(notificationsApi, "markAllNotificationsRead").mockResolvedValue()
    const count = vi.spyOn(scheduledFollowUpsApi, "fetchUnreadNotificationCount").mockResolvedValue(0)
    // A logged-in user owns the sidebar count.
    await refreshUnreadNoticeCount(7)
    count.mockClear()

    renderNotices()
    await userEvent.click(await screen.findByRole("button", { name: "Marcar todas como leídas" }))

    expect(markAll).toHaveBeenCalledTimes(1)
    await waitFor(() => expect(screen.queryByText(/sin leer/)).not.toBeInTheDocument())
    expect(screen.queryByRole("button", { name: "Marcar como leída" })).not.toBeInTheDocument()
    expect(count).toHaveBeenCalled()
  })

  it("keeps the notices and says so when marking all of them fails", async () => {
    vi.spyOn(scheduledFollowUpsApi, "fetchMyFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchNotifications").mockResolvedValue([notice("n1"), notice("n2")])
    vi.spyOn(notificationsApi, "markAllNotificationsRead").mockRejectedValue(new Error("boom"))
    vi.spyOn(scheduledFollowUpsApi, "fetchUnreadNotificationCount").mockResolvedValue(2)

    renderNotices()
    await userEvent.click(await screen.findByRole("button", { name: "Marcar todas como leídas" }))

    expect(await screen.findByText("No pudimos marcar los avisos como leídos.")).toBeInTheDocument()
    expect(screen.getByText("2 avisos sin leer")).toBeInTheDocument()
    expect(screen.getAllByRole("button", { name: "Marcar como leída" })).toHaveLength(2)
  })
})
