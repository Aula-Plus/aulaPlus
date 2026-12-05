import { render, screen, within } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes } from "react-router-dom"
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { GroupTrackingPage } from "./GroupTrackingPage"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import * as trackingApi from "./trackingApi"
import * as performanceApi from "./performanceApi"
import * as followUpsApi from "./scheduledFollowUpsApi"
import * as resourcesApi from "@/features/resources/resourcesApi"
import * as upcomingApi from "@/features/groups/upcomingApi"
import * as myWorkApi from "@/features/my-work/myWorkApi"
import * as indicatorViewsApi from "@/features/indicators/indicatorViewsApi"
import type { GroupTracking, Role } from "@/types"

const DOT = "Tiene ajuste vigente, PTP o acompañante"

function tracking(): GroupTracking {
  return {
    group: {
      id: 1,
      name: "3° A",
      level: "Primaria",
      school_year: 2026,
      group_profile: null,
      related_documents: null,
      education_level: null,
      school_grade: null,
      teachers: [],
    },
    students: [
      { id: 3, full_name: "Juan Pérez", open_alerts_count: 2, has_active_accommodations: true, has_support: true },
      { id: 4, full_name: "Ana Gómez", open_alerts_count: 0, has_active_accommodations: false, has_support: false },
    ],
    trend: { period_days: 30, comments_count: 8 },
  }
}

/** What the API sends a teacher: no per-student flags. */
function teacherTracking(): GroupTracking {
  const data = tracking()
  data.students = data.students.map(({ id, full_name, open_alerts_count }) => ({ id, full_name, open_alerts_count }))
  return data
}

function renderPage(role: Role = "teacher", path = "/clases/1/seguimiento") {
  const value: AuthContextValue = {
    user: { id: 1, name: "Ana", email: "ana@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }

  return render(
    <AuthContext value={value}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/clases/:id/seguimiento" element={<GroupTrackingPage />} />
        </Routes>
      </MemoryRouter>
    </AuthContext>,
  )
}

describe("GroupTrackingPage", () => {
  beforeEach(() => {
    // Every block of every tab answers, so a tab that fails to render shows up.
    vi.spyOn(trackingApi, "fetchGroupComments").mockResolvedValue([])
    vi.spyOn(indicatorViewsApi, "fetchGroupIndicators").mockResolvedValue({ school_year: 2026, indicators: [], crossings: null })
    vi.spyOn(trackingApi, "fetchCommentCategories").mockResolvedValue([])
    vi.spyOn(trackingApi, "fetchGroupAlerts").mockResolvedValue([])
    vi.spyOn(trackingApi, "fetchGroupAccommodationsSummary").mockResolvedValue([
      { type: "Más tiempo en evaluaciones", category: "access", student_count: 2 },
    ])
    vi.spyOn(followUpsApi, "fetchGroupScheduledFollowUps").mockResolvedValue([])
    vi.spyOn(performanceApi, "fetchGroupPerformanceTimeline").mockResolvedValue({
      results: [],
      marks: [],
    })
    vi.spyOn(resourcesApi, "fetchGroupResources").mockResolvedValue({
      can_manage: true,
      can_add_own: true,
      school: [],
      group: [],
    })
    vi.spyOn(upcomingApi, "fetchGroupUpcoming").mockResolvedValue({
      group: { id: 1, name: "3° A" },
      from: "2026-12-10",
      until: "2026-12-24",
      classes: [
        {
          id: 77,
          title: "Fracciones",
          subject: { id: 2, name: "Matemática" },
          date: "2026-12-15",
          time: null,
          followed: false,
        },
      ],
      assessments: [],
    })
    vi.spyOn(myWorkApi, "fetchScopedClassSessions").mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
      filters: { groups: [], grades: [], subjects: [] },
    })
    vi.spyOn(myWorkApi, "fetchScopedAssessments").mockResolvedValue({
      data: [],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 0 },
      filters: { groups: [], grades: [], subjects: [] },
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it("shows a teacher only the name and «Ver alumno» (PA-141)", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(teacherTracking())

    renderPage("teacher")

    expect(await screen.findByText("Perfil del grupo — 3° A")).toBeInTheDocument()
    expect(screen.getAllByRole("columnheader").map((header) => header.textContent)).toEqual(["Nombre", ""])
    expect(screen.queryByRole("img", { name: DOT })).not.toBeInTheDocument()
    const juan = screen.getByText("Juan Pérez").closest("tr") as HTMLElement
    expect(juan.textContent).toBe("Juan PérezVer alumno")
    expect(within(juan).getByRole("link", { name: "Ver alumno" })).toHaveAttribute("href", "/alumnos/3/seguimiento")
  })

  it.each<Role>(["psychopedagogue", "director"])(
    "shows %s a dot, with no number nor text, next to who has support",
    async (role) => {
      vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(tracking())

      renderPage(role)

      expect(await screen.findByText("Perfil del grupo — 3° A")).toBeInTheDocument()
      expect(screen.queryByRole("columnheader", { name: "Alertas abiertas" })).not.toBeInTheDocument()
      expect(screen.queryByRole("columnheader", { name: "Ajustes activos" })).not.toBeInTheDocument()
      const juan = screen.getByText("Juan Pérez").closest("tr") as HTMLElement
      const dot = within(juan).getByRole("img", { name: DOT })
      expect(dot).toHaveAttribute("title", DOT)
      expect(dot.textContent).toBe("")
      expect(juan.textContent).toBe("Juan PérezVer alumno")
      const ana = screen.getByText("Ana Gómez").closest("tr") as HTMLElement
      expect(within(ana).queryByRole("img", { name: DOT })).not.toBeInTheDocument()
    },
  )

  it("no longer shows the trend counter nor the 'Comentarios cargados' card", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(tracking())

    renderPage("psychopedagogue")

    expect(await screen.findByText("Perfil del grupo — 3° A")).toBeInTheDocument()
    expect(screen.queryByText("Evaluaciones tomadas")).not.toBeInTheDocument()
    expect(screen.queryByText(/Tendencia de los últimos/)).not.toBeInTheDocument()
    expect(screen.queryByText("Comentarios cargados")).not.toBeInTheDocument()
    expect(screen.queryByText("Alertas del grupo")).not.toBeInTheDocument()
  })

  it.each<[Role, GroupTracking]>([
    ["teacher", teacherTracking()],
    ["psychopedagogue", tracking()],
    ["director", tracking()],
  ])("splits the profile of %s into the tabs of screen 03, each with its block", async (role, data) => {
    const user = userEvent.setup()
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(data)

    renderPage(role)

    expect(await screen.findByText("Perfil del grupo — 3° A")).toBeInTheDocument()
    const tablist = screen.getByRole("tablist", { name: "Secciones del grupo" })
    expect(
      within(tablist)
        .getAllByRole("tab")
        .map((tab) => tab.textContent),
    ).toEqual([
      "Alumnos",
      "Seguimiento",
      "Comentarios",
      "Ajustes activos",
      "Programa y cobertura",
      "Evolución",
      "Recursos disponibles",
    ])
    expect(screen.queryByRole("tab", { name: "Cruces" })).not.toBeInTheDocument()

    // «Alumnos» opens first and holds only the list.
    expect(screen.getByRole("tab", { name: "Alumnos" })).toHaveAttribute("aria-selected", "true")
    expect(screen.getByText("Juan Pérez")).toBeInTheDocument()
    expect(screen.queryByText("Comentarios del grupo")).not.toBeInTheDocument()

    await user.click(screen.getByRole("tab", { name: "Seguimiento" }))
    expect(screen.getByRole("tab", { name: "Seguimiento" })).toHaveAttribute("aria-selected", "true")
    expect(await screen.findByText("Seguimientos fuera de fecha")).toBeInTheDocument()
    expect(screen.queryByText("Juan Pérez")).not.toBeInTheDocument()

    await user.click(screen.getByRole("tab", { name: "Comentarios" }))
    expect(await screen.findByText(/Comentarios del grupo/)).toBeInTheDocument()

    await user.click(screen.getByRole("tab", { name: "Ajustes activos" }))
    expect(await screen.findByText("Más tiempo en evaluaciones")).toBeInTheDocument()
    expect(screen.getByRole("tabpanel")).toHaveAttribute("aria-labelledby", "tab-accommodations")

    await user.click(screen.getByRole("tab", { name: "Programa y cobertura" }))
    expect(await screen.findByRole("link", { name: "Matemática · Fracciones" })).toHaveAttribute("href", "/clase/77")

    await user.click(screen.getByRole("tab", { name: "Evolución" }))
    expect(await screen.findByText("Desempeño del grupo")).toBeInTheDocument()

    await user.click(screen.getByRole("tab", { name: "Recursos disponibles" }))
    expect(await screen.findByText("Recursos disponibles · Del colegio y del grupo")).toBeInTheDocument()
  })

  it("opens «Programa y cobertura» from the «Próximas clases» shortcut of the header, in the same profile", async () => {
    const user = userEvent.setup()
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(tracking())

    renderPage("psychopedagogue")

    await screen.findByText("Perfil del grupo — 3° A")
    expect(screen.queryByRole("link", { name: "Próximas clases" })).not.toBeInTheDocument()
    await user.click(screen.getByRole("button", { name: "Próximas clases" }))

    expect(screen.getByRole("tab", { name: "Programa y cobertura" })).toHaveAttribute("aria-selected", "true")
    expect(await screen.findByText("Próximas evaluaciones")).toBeInTheDocument()
  })

  it("puts «Indicadores del grupo» inside «Cruces», shown only when there is something (Eitán, 05/12)", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(tracking())
    vi.spyOn(indicatorViewsApi, "fetchGroupIndicators").mockResolvedValue({
      school_year: 2026,
      indicators: [],
      crossings: { students_count: 2, readings: [{ id: 2, name: "Lectura baja", count: 2 }] },
    })

    renderPage("director", "/clases/1/seguimiento?solapa=cruces")

    await screen.findByText("Perfil del grupo — 3° A")
    expect(await screen.findByRole("tab", { name: "Cruces" })).toHaveAttribute("aria-selected", "true")
    expect(screen.getByRole("heading", { name: "Indicadores del grupo" })).toBeInTheDocument()
    expect(screen.getByTestId("group-crossings-count")).toHaveTextContent("2 alumnos cumplen")
  })

  it("opens the tab named in the link (?solapa=programa)", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(tracking())

    renderPage("director", "/clases/1/seguimiento?solapa=programa")

    await screen.findByText("Perfil del grupo — 3° A")
    expect(screen.getByRole("tab", { name: "Programa y cobertura" })).toHaveAttribute("aria-selected", "true")
    expect(await screen.findByText("Próximas evaluaciones")).toBeInTheDocument()
  })

  it("lists every class and assessment of the group in «Programa y cobertura» for Psicopedagogía and Dirección (ClickUp 1dfd3mc6fjv)", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(tracking())

    renderPage("director", "/clases/1/seguimiento?solapa=programa&ver=evaluaciones")

    expect(await screen.findByText("Todavía no hay evaluaciones de este grupo.")).toBeInTheDocument()
    expect(myWorkApi.fetchScopedAssessments).toHaveBeenCalledWith({ kind: "group", id: 1 }, {})
  })

  it("leaves that list out for a teacher, who has «Mis clases» instead", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(teacherTracking())

    renderPage("teacher", "/clases/1/seguimiento?solapa=programa")

    expect(await screen.findByText("Próximas evaluaciones")).toBeInTheDocument()
    expect(screen.queryByText("Clases y evaluaciones")).not.toBeInTheDocument()
    expect(myWorkApi.fetchScopedClassSessions).not.toHaveBeenCalled()
  })

  it("keeps «Recursos disponibles» visible when empty, with where to add the first one", async () => {
    vi.spyOn(trackingApi, "fetchGroupTracking").mockResolvedValue(teacherTracking())

    renderPage("teacher", "/clases/1/seguimiento?solapa=recursos")

    expect(await screen.findByText("Todavía no se sumaron recursos al grupo.")).toBeInTheDocument()
    expect(screen.getByRole("textbox", { name: "Agregar un recurso del grupo" })).toBeInTheDocument()
  })
})
