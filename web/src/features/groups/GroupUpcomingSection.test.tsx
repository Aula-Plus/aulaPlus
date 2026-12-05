import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import * as followApi from "@/features/calendar/followApi"
import * as upcomingApi from "./upcomingApi"
import { GroupUpcomingRedirect, GroupUpcomingSection } from "./GroupUpcomingSection"

const upcoming: upcomingApi.GroupUpcoming = {
  group: { id: 3, name: "5°A" },
  from: "2026-12-10",
  until: "2026-12-24",
  classes: [
    { id: 77, title: "Fracciones equivalentes", subject: { id: 2, name: "Matemática" }, date: "2026-12-15", time: "10:15", followed: false },
  ],
  assessments: [{ id: 5, type: "written", subject: { id: 2, name: "Matemática" }, date: "2026-12-18", followed: true }],
}

function renderPage() {
  return render(
    <MemoryRouter>
      <GroupUpcomingSection groupId={3} />
    </MemoryRouter>,
  )
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("GroupUpcomingSection", () => {
  it("lists the group's next classes and assessments, each with its link and «Seguir»", async () => {
    const fetch = vi.spyOn(upcomingApi, "fetchGroupUpcoming").mockResolvedValue(upcoming)
    const follow = vi.spyOn(followApi, "setFollowing").mockResolvedValue(true)
    const user = userEvent.setup()
    renderPage()

    expect(await screen.findByText(/Seguí una y queda en tu calendario/)).toBeInTheDocument()
    expect(fetch).toHaveBeenCalledWith(3)
    expect(screen.getByRole("link", { name: "Matemática · Fracciones equivalentes" })).toHaveAttribute("href", "/clase/77")
    expect(screen.getByRole("link", { name: "Todas las evaluaciones" })).toHaveAttribute("href", "/clases/3/evaluaciones")
    // The assessment is already followed; the class is not.
    expect(screen.getByRole("button", { name: "Dejar de seguir" })).toBeInTheDocument()

    await user.click(screen.getByRole("button", { name: "Seguir" }))
    expect(follow).toHaveBeenCalledWith({ kind: "class", id: 77 }, true)
    expect(await screen.findAllByRole("button", { name: "Dejar de seguir" })).toHaveLength(2)
  })

  it("says when there is nothing in the next two weeks", async () => {
    vi.spyOn(upcomingApi, "fetchGroupUpcoming").mockResolvedValue({ ...upcoming, classes: [], assessments: [] })
    renderPage()

    expect(await screen.findByText("No hay clases en las próximas dos semanas.")).toBeInTheDocument()
    expect(screen.getByText("No hay evaluaciones en las próximas dos semanas.")).toBeInTheDocument()
  })

  it("tells when the list could not be loaded", async () => {
    vi.spyOn(upcomingApi, "fetchGroupUpcoming").mockRejectedValue(new Error("403"))
    renderPage()

    expect(await screen.findByText("No pudimos cargar las próximas clases y evaluaciones.")).toBeInTheDocument()
  })

  it("sends the old page of its own to the «Programa y cobertura» tab of the profile", async () => {
    render(
      <MemoryRouter initialEntries={["/clases/3/proximas"]}>
        <Routes>
          <Route path="/clases/:id/proximas" element={<GroupUpcomingRedirect />} />
          <Route path="/clases/:id/seguimiento" element={<p>Perfil del grupo</p>} />
        </Routes>
      </MemoryRouter>,
    )

    expect(await screen.findByText("Perfil del grupo")).toBeInTheDocument()
  })
})
