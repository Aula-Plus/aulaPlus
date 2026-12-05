import { render, screen, waitFor, within } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { AxiosError } from "axios"
import { MemoryRouter, Route, Routes } from "react-router-dom"
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { StudentTrackingPage } from "./StudentTrackingPage"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import * as trackingApi from "./trackingApi"
import * as scheduledFollowUpsApi from "./scheduledFollowUpsApi"
import * as performanceApi from "./performanceApi"
import * as subjectsApi from "@/features/subjects/subjectsApi"
import * as reportFiles from "@/features/reports/openReportFile"
import * as indicatorViewsApi from "@/features/indicators/indicatorViewsApi"
import type { Accommodation, Role, StudentTracking } from "@/types"

function baseTracking(): StudentTracking {
  return {
    student: {
      id: 3,
      full_name: "Juan Pérez",
      photo_url: null,
      birth_date: "2015-03-01",
      enrollment_year: 2024,
      has_therapeutic_companion: true,
      groups: [{ id: 1, name: "3° A", school_year: 2026 }],
    },
    team_summary: null,
    support_chips: { accommodations: [], barriers: [] },
    recent_assessments: [
      { id: 10, group_id: 1, subject_id: 3, type: "written", variant_number: 2, created_at: "2026-08-01T10:00:00+00:00" },
    ],
    accommodations_count: 1,
    barriers_count: 0,
    recent_comments: [],
    open_alerts_count: 1,
    overall_average: 8,
    by_subject: [
      { subject_id: 1, subject_name: "Matemática", average: 7, assessment_count: 2 },
    ],
    grades: [
      { id: 1, assessment_id: 10, subject_id: 1, subject_name: "Matemática", type: "written", administered_at: "2026-08-01", score: 7, accommodations: [] },
    ],
    grades_truncated: false,
    grades_view: { mode: "own_subject", restricted: false, own_subject_ids: [], cutoff_at: null },
  }
}

function pendingAccommodation(overrides: Partial<Accommodation> = {}): Accommodation {
  return {
    id: 77,
    student_id: 3,
    type: "Tiempo extra en evaluaciones",
    category: "access",
    starts_on: "2026-03-15",
    subjects: [],
    assessment_types: null,
    active: true,
    deactivated_on: null,
    description: "Doble tiempo en pruebas escritas.",
    focus_area: null,
    origin: null,
    origin_report_id: null,
    is_effective: false,
    review_status: null,
    proposed_by_id: null,
    proposed_as: null,
    proposed_by_name: null,
    reviewed_by_id: null,
    reviewed_by_name: null,
    reviewed_at: null,
    review_note: null,
    observation: null,
    created_by_id: 5,
    created_at: "2026-08-05T10:00:00+00:00",
    updated_at: "2026-08-05T10:00:00+00:00",
    ...overrides,
  }
}

function renderPage(role: Role, userId = 1) {
  const value: AuthContextValue = {
    user: { id: userId, name: "Ana", email: "ana@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }

  return render(
    <AuthContext value={value}>
      <MemoryRouter initialEntries={["/alumnos/3/seguimiento"]}>
        <Routes>
          <Route path="/alumnos/:id/seguimiento" element={<StudentTrackingPage />} />
        </Routes>
      </MemoryRouter>
    </AuthContext>,
  )
}

/** Switch to a profile tab once the page has loaded (the seven tabs are always present). */
async function openTab(name: string) {
  await userEvent.click(await screen.findByRole("tab", { name }))
}

describe("StudentTrackingPage", () => {
  beforeEach(() => {
    // The embedded ScheduledFollowUpsPanel and StudentPerformanceChart both
    // self-fetch on mount; stub them so these tests (about alerts/
    // accommodations/comments) don't hit the network.
    vi.spyOn(scheduledFollowUpsApi, "fetchScheduledFollowUps").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchFollowUpCandidates").mockResolvedValue([])
    vi.spyOn(trackingApi, "fetchCommentCategories").mockResolvedValue([])
    vi.spyOn(trackingApi, "fetchStudentCommentShares").mockResolvedValue([])
    vi.spyOn(trackingApi, "fetchAccommodationProposals").mockResolvedValue([])
    vi.spyOn(subjectsApi, "fetchSubjects").mockResolvedValue([
      { id: 4, name: "Matemática", short_code: null, color: null },
      { id: 5, name: "Ciencias", short_code: null, color: null },
    ])
    vi.spyOn(subjectsApi, "fetchTaughtSubjects").mockResolvedValue([{ id: 4, name: "Matemática" }])
    vi.spyOn(performanceApi, "fetchStudentPerformanceTimeline").mockResolvedValue({
      results: [],
      marks: [],
    })
    vi.spyOn(indicatorViewsApi, "fetchStudentIndicators").mockResolvedValue({ indicators: [], crossings: null })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it("renders the student header, indicators and a clinical alert with a resolve button for a school-wide role", async () => {
    const tracking = baseTracking()
    tracking.alerts = [
      {
        id: 5,
        student_id: 3,
        type: "performance",
        severity: "medium",
        description: "Desempeño bajo sostenido.",
        resolved: false,
        resolved_by_id: null,
        resolved_at: null,
        created_at: "2026-08-10T10:00:00+00:00",
      },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const resolveAlert = vi.spyOn(trackingApi, "resolveAlert").mockResolvedValue({
      ...tracking.alerts[0],
      resolved: true,
    })

    renderPage("psychopedagogue")

    expect(await screen.findByText("Perfil del alumno — Juan Pérez")).toBeInTheDocument()
    expect(screen.getByText("Desempeño bajo sostenido.")).toBeInTheDocument()
    // PA-124: from the student, the next classes and assessments of their group.
    expect(screen.getByRole("link", { name: /Próximas clases y evaluaciones de 3° A/ })).toHaveAttribute(
      "href",
      "/clases/1/seguimiento?solapa=programa",
    )

    await userEvent.click(screen.getByRole("button", { name: /resolver/i }))
    expect(resolveAlert).toHaveBeenCalledWith(5)
  })

  it("shows the «Acompañante terapéutico» section with the companion's role rows to a teacher", async () => {
    const tracking = baseTracking()
    tracking.therapeutic_companions = [
      {
        id: 3,
        name: "Romina Silva",
        weekly_hours: 6,
        days: ["tuesday", "thursday"],
        specifications: [
          { id: 30, subject: null, moment: "Recreos", activity: "Acompaña la integración" },
          { id: 31, subject: { id: 4, name: "Matemática" }, moment: null, activity: "Le lee la consigna" },
        ],
      },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")

    const section = await screen.findByTestId("companion-section")
    expect(within(section).getByText("Romina Silva · 6 h semanales · Martes y jueves")).toBeInTheDocument()
    expect(within(section).getByRole("columnheader", { name: "Qué hace el acompañante" })).toBeInTheDocument()
    const all = within(section).getByText("Todas").closest("tr") as HTMLElement
    expect(within(all).getByText("Recreos")).toBeInTheDocument()
    expect(within(all).getByText("Acompaña la integración")).toBeInTheDocument()
    const math = within(section).getByText("Matemática").closest("tr") as HTMLElement
    expect(within(math).getByText("Le lee la consigna")).toBeInTheDocument()
  })

  it("shows Dirección the companion's full role rows, what the companion does included", async () => {
    const tracking = baseTracking()
    // What the server sends Dirección: the full rows (Eitán, 03/12).
    tracking.therapeutic_companions = [
      {
        id: 3,
        name: "Romina Silva",
        weekly_hours: 6,
        days: ["tuesday"],
        specifications: [{ id: 31, subject: { id: 4, name: "Matemática" }, moment: "Evaluaciones", activity: "Le lee la consigna" }],
      },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("director")

    const section = await screen.findByTestId("companion-section")
    expect(within(section).getByText("Evaluaciones")).toBeInTheDocument()
    expect(within(section).getByText("Matemática")).toBeInTheDocument()
    expect(within(section).getByRole("columnheader", { name: "Qué hace el acompañante" })).toBeInTheDocument()
    expect(within(section).getByText("Le lee la consigna")).toBeInTheDocument()
  })

  it("shows the overall average and per-subject performance", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByText("Perfil del alumno — Juan Pérez")).toBeInTheDocument()
    expect(screen.getByText(/promedio general/i)).toBeInTheDocument()
    expect(screen.getByText("Desempeño por materia")).toBeInTheDocument()
    expect(screen.getAllByText("Matemática").length).toBeGreaterThan(0)
  })

  // ClickUp 1dfd3mc6fjv, F7: each recent assessment says its subject, there
  // is no «Variante», and the card says what it lists.
  it("names the subject of each recent assessment and drops «Variante»", async () => {
    const tracking = baseTracking()
    tracking.recent_assessments = [
      {
        id: 10,
        group_id: 1,
        subject_id: 3,
        subject_name: "Ciencias Naturales",
        type: "written",
        variant_number: 2,
        created_at: "2026-08-01T10:00:00+00:00",
      },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByText("Ciencias Naturales")).toBeInTheDocument()
    expect(screen.getByText("Las últimas evaluaciones creadas en sus grupos, de cualquier materia.")).toBeInTheDocument()
    expect(screen.queryByRole("columnheader", { name: "Variante" })).not.toBeInTheDocument()
    expect(screen.getAllByRole("columnheader", { name: "Materia" }).length).toBeGreaterThan(0)
  })

  // ClickUp 1dfd3mc6exj: never «0 evaluaciones» over loaded levels; the card
  // waits for the averages sketch.
  it("hides «Desempeño por materia» when the student has results recorded as a level", async () => {
    const tracking = baseTracking()
    tracking.by_subject = [
      { subject_id: 1, subject_name: "Matemática", average: 0, assessment_count: 0, scale_level_count: 2 },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByText("Perfil del alumno — Juan Pérez")).toBeInTheDocument()
    expect(screen.queryByText("Desempeño por materia")).not.toBeInTheDocument()
    expect(screen.queryByText(/0 evaluaciones/)).not.toBeInTheDocument()
  })

  it("tells a restricted teacher which cutoff the other subjects' grades are from", async () => {
    const tracking = baseTracking()
    tracking.grades_view = { mode: "all_periodic", restricted: true, own_subject_ids: [1], cutoff_at: "2026-07-01" }
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByRole("note")).toHaveTextContent(
      /calificaciones de otras materias cargadas antes del corte del/i,
    )
  })

  it("hides the general average from a teacher limited to their own subjects", async () => {
    const tracking = baseTracking()
    tracking.overall_average = null
    tracking.grades_view = { mode: "own_subject", restricted: true, own_subject_ids: [1], cutoff_at: null }
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByText("Desempeño por materia")).toBeInTheDocument()
    expect(screen.queryByText(/promedio general/i)).not.toBeInTheDocument()
  })

  it("shows, next to each grade, the accommodations that were active that day", async () => {
    const tracking = baseTracking()
    tracking.grades = [
      {
        id: 1,
        assessment_id: 10,
        subject_id: 1,
        subject_name: "Matemática",
        type: "written",
        administered_at: "2026-04-10",
        score: 7,
        accommodations: [
          { id: 5, label: "Calculadora" },
          { id: 6, label: "Tiempo extendido" },
        ],
      },
      {
        id: 2,
        assessment_id: 11,
        subject_id: 1,
        subject_name: "Matemática",
        type: "oral",
        administered_at: "2026-04-20",
        score: 9,
        accommodations: [],
      },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByRole("columnheader", { name: "Ajustes activos ese día" })).toBeInTheDocument()
    const [written, oral] = screen
      .getAllByRole("row")
      .filter((row) => within(row).queryByText(/^(7|9)$/))
    const writtenAccommodations = within(written).getByRole("list", { name: "Ajustes activos ese día" })
    expect(within(writtenAccommodations).getAllByRole("listitem").map((item) => item.textContent)).toEqual([
      "Calculadora",
      "Tiempo extendido",
    ])
    expect(within(oral).getByText("Ninguno")).toBeInTheDocument()
  })

  it("says when the grades list only shows the most recent ones", async () => {
    const tracking = baseTracking()
    tracking.grades_truncated = true
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByText(/se muestran las 1 calificaciones más recientes/i)).toBeInTheDocument()
  })

  it("shows an empty state for per-subject performance when there are no scores", async () => {
    const tracking = baseTracking()
    tracking.overall_average = null
    tracking.by_subject = []
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Evaluaciones")

    expect(await screen.findByText("Perfil del alumno — Juan Pérez")).toBeInTheDocument()
    expect(screen.getByText(/sin evaluaciones por materia/i)).toBeInTheDocument()
  })

  it("shows an alert count only (no detail, no resolve) when the viewer lacks clinical access", async () => {
    // A teacher's payload omits the clinical arrays entirely (server-side gate).
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")

    expect(await screen.findByText("Perfil del alumno — Juan Pérez")).toBeInTheDocument()
    expect(screen.getByText(/no tenés permiso para ver el detalle clínico/i)).toBeInTheDocument()
    expect(screen.queryByRole("button", { name: /resolver/i })).not.toBeInTheDocument()
  })

  it("lets a teacher propose an accommodation from the file, with what they observed (ClickUp 1dfd3mc55zu)", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Ajustes")

    await userEvent.click(await screen.findByRole("button", { name: "Proponer ajuste" }))
    const dialog = await screen.findByRole("dialog")
    expect(within(dialog).getByText(/la ven solo vos y Psicopedagogía/)).toBeInTheDocument()
    expect(within(dialog).getByLabelText("Lo que observaste (opcional)")).toBeInTheDocument()
    // Neither «Origen» nor «Vigente desde»: psychopedagogy sets them.
    expect(within(dialog).queryByLabelText("Origen")).not.toBeInTheDocument()
    expect(within(dialog).queryByLabelText("Vigente desde")).not.toBeInTheDocument()
  })

  it("offers a proposing teacher only the subjects they give the student (answer 2B)", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Ajustes")

    await userEvent.click(await screen.findByRole("button", { name: "Proponer ajuste" }))
    const dialog = await screen.findByRole("dialog")
    expect(within(dialog).getByText(/entre las materias que le das al alumno/)).toBeInTheDocument()
    expect(subjectsApi.fetchTaughtSubjects).toHaveBeenCalled()
    expect(subjectsApi.fetchSubjects).not.toHaveBeenCalled()
  })

  it("shows a teacher only their own proposals, and nothing while they have none", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Ajustes")

    await screen.findByRole("button", { name: "Proponer ajuste" })
    expect(trackingApi.fetchAccommodationProposals).toHaveBeenCalledWith(3)
    expect(screen.queryByText("Propuestas de ajuste")).not.toBeInTheDocument()
    expect(screen.queryByText("Tus propuestas de ajuste")).not.toBeInTheDocument()
  })

  it("tells a teacher their pending proposal is being reviewed and lets them withdraw it", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    vi.mocked(trackingApi.fetchAccommodationProposals).mockResolvedValue([
      pendingAccommodation({ review_status: "pending", proposed_by_id: 1, proposed_as: "teacher", proposed_by_name: "Ana" }),
    ])

    renderPage("teacher")
    await openTab("Ajustes")

    expect(await screen.findByText("Tus propuestas de ajuste")).toBeInTheDocument()
    expect(screen.getByText(/Psicopedagogía la está revisando/)).toBeInTheDocument()
    expect(screen.getByRole("button", { name: "Retirar propuesta" })).toBeInTheDocument()
    expect(screen.queryByRole("button", { name: "Confirmar" })).not.toBeInTheDocument()
  })

  it("does not show the change-history links to a teacher", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    expect(screen.queryByRole("link", { name: /historial de cambios/i })).not.toBeInTheDocument()

    await openTab("Documentos")
    expect(screen.queryByRole("link", { name: /historial de cambios/i })).not.toBeInTheDocument()
  })

  it.each(["director", "psychopedagogue"] as const)(
    "shows «Ver historial de cambios» (not the old «quién abrió») in Documentos to a %s",
    async (role) => {
      vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
      vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

      renderPage(role)

      const headerLink = await screen.findByRole("link", { name: /ver historial de cambios/i })
      expect(headerLink).toHaveAttribute("href", "/alumnos/3/historial")

      await openTab("Documentos")
      const links = screen.getAllByRole("link", { name: /ver historial de cambios/i })
      expect(links).toHaveLength(2)
      expect(links.every((link) => link.getAttribute("href") === "/alumnos/3/historial")).toBe(true)
      expect(screen.queryByText(/quién abrió esta ficha/i)).not.toBeInTheDocument()
    },
  )

  it("links and validates a barrier↔accommodation, updating the panel in place", async () => {
    const tracking = baseTracking()
    // A director user (id 1) can view the panel; but per BarrierPolicy::update
    // only teacher/psychopedagogue can propose, so we use psychopedagogue here
    // to exercise both the link form and the validate action against a link
    // that a DIFFERENT user proposed.
    tracking.accommodations = [
      { ...pendingAccommodation(), id: 91, active: true },
    ]
    tracking.barriers = [
      { id: 55, description: "Dificultad de atención sostenida", coping_strategy: null, active: true },
    ]
    tracking.barriers_count = 1
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    // Panel opens empty…
    const fetchLinks = vi
      .spyOn(trackingApi, "fetchBarrierAccommodations")
      .mockResolvedValueOnce([])
    // …then a link is created against a DIFFERENT proposer so the current
    // psychopedagogue (id 1) may validate it (four-eyes rule).
    const linkApi = vi.spyOn(trackingApi, "linkAccommodationToBarrier").mockResolvedValue({
      id: 91,
      type: "Tiempo extra en evaluaciones",
      description: "Doble tiempo en pruebas escritas.",
      focus_area: null,
      proposed_by_id: 999,
      validated: false,
      validated_by_id: null,
    })
    const validateApi = vi
      .spyOn(trackingApi, "validateBarrierAccommodation")
      .mockResolvedValue({
        id: 91,
        type: "Tiempo extra en evaluaciones",
        description: "Doble tiempo en pruebas escritas.",
        focus_area: null,
        proposed_by_id: 999,
        validated: true,
        validated_by_id: 1,
      })

    renderPage("psychopedagogue")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    await userEvent.click(screen.getByRole("button", { name: /ver ajustes vinculados/i }))
    expect(fetchLinks).toHaveBeenCalledWith(55)
    await screen.findByText(/todavía no hay ajustes vinculados/i)

    await userEvent.click(screen.getByLabelText(/vincular ajuste existente/i))
    await userEvent.click(await screen.findByRole("button", { name: /tiempo extra/i }))
    await userEvent.click(screen.getByRole("button", { name: /^vincular$/i }))
    expect(linkApi).toHaveBeenCalledWith(55, 91)
    expect(await screen.findByText(/pendiente de validación/i)).toBeInTheDocument()

    await userEvent.click(screen.getByRole("button", { name: /validar/i }))
    expect(validateApi).toHaveBeenCalledWith(55, 91)
    expect(await screen.findByText(/^validada$/i)).toBeInTheDocument()
    // Validate action must NOT re-fetch the whole barrier list.
    expect(fetchLinks).toHaveBeenCalledTimes(1)
  })

  it("hides the 'Validar' button entirely when the current user is the proposer (four-eyes rule)", async () => {
    const tracking = baseTracking()
    tracking.accommodations = []
    tracking.barriers = [
      { id: 55, description: "Barrera X", coping_strategy: null, active: true },
    ]
    tracking.barriers_count = 1
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    // Same id as the auth user (userId = 7 below).
    vi.spyOn(trackingApi, "fetchBarrierAccommodations").mockResolvedValue([
      {
        id: 91,
        type: "Ajuste X",
        description: null,
        focus_area: null,
        proposed_by_id: 7,
        validated: false,
        validated_by_id: null,
      },
    ])

    renderPage("psychopedagogue", 7)
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    await userEvent.click(screen.getByRole("button", { name: /ver ajustes vinculados/i }))
    const panel = await screen.findByText("Ajuste X")
    // The "Pendiente" badge should be there, but NOT a Validar button.
    expect(within(panel.closest("li") as HTMLElement).getByText(/pendiente/i)).toBeInTheDocument()
    expect(
      within(panel.closest("li") as HTMLElement).queryByRole("button", { name: /validar/i }),
    ).not.toBeInTheDocument()
  })

  // ── Sesión 12: accommodation create/edit + per-instance deactivation ──────

  it("does not allow submitting a new accommodation without a category", async () => {
    const tracking = baseTracking()
    tracking.accommodations = []
    tracking.accommodations_count = 0
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const create = vi.spyOn(trackingApi, "createAccommodation").mockResolvedValue({
      ...pendingAccommodation(),
      id: 200,
      category: "content",
      is_effective: true,
    })

    renderPage("psychopedagogue")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    await userEvent.click(screen.getByRole("button", { name: /nuevo ajuste/i }))

    // Fill everything except the category, then try to save.
    await userEvent.type(screen.getByLabelText(/nombre del ajuste/i), "Lectura en voz alta")
    await userEvent.type(screen.getByLabelText(/descripción/i), "El docente lee la consigna")
    await userEvent.type(screen.getByLabelText(/área de enfoque/i), "Comprensión")
    await userEvent.click(screen.getByRole("button", { name: /^guardar$/i }))

    // Exact match (not a substring regex) so it hits the error message, not the
    // "Elegí el tipo de ajuste…" placeholder option.
    expect(await screen.findByText("Elegí el tipo de ajuste")).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()

    // Now choose a category and the write goes through with it.
    await userEvent.click(screen.getByLabelText(/^tipo de ajuste$/i))
    await userEvent.click(await screen.findByRole("button", { name: "Contenido" }))

    // Scope: since when, which subjects, which assessment types.
    const startsOn = screen.getByLabelText(/vigente desde/i)
    await userEvent.clear(startsOn)
    await userEvent.type(startsOn, "2026-04-02")
    await userEvent.click(screen.getByLabelText(/materias donde aplica/i))
    await userEvent.click(await screen.findByRole("button", { name: "Matemática" }))
    await userEvent.click(screen.getByRole("checkbox", { name: "Escrita" }))
    await userEvent.click(screen.getByRole("button", { name: /^guardar$/i }))

    expect(create).toHaveBeenCalledWith(3, {
      type: "Lectura en voz alta",
      description: "El docente lee la consigna",
      focus_area: "Comprensión",
      category: "content",
      active: true,
      starts_on: "2026-04-02",
      subject_ids: [4],
      assessment_types: ["written"],
      // «Origen» comes prefilled for what psychopedagogy registers itself.
      origin: "Registrado por Psicopedagogía",
    })
  })

  // ClickUp 86e3qkwkk: direction proposes; psychopedagogy confirms.
  it("lets direction propose an accommodation for psychopedagogy's review", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [pendingAccommodation({ id: 5, is_effective: true })]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const create = vi
      .spyOn(trackingApi, "createAccommodation")
      .mockResolvedValue(pendingAccommodation({ id: 201, review_status: "pending" }))
    vi.spyOn(scheduledFollowUpsApi, "fetchFollowUpCandidates").mockResolvedValue([
      { id: 30, name: "Laura Ferrando", role: "psychopedagogue" },
      { id: 31, name: "Marta Psico", role: "psychopedagogue" },
    ])

    renderPage("director")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    // Direction never edits an accommodation in force.
    expect(screen.queryByRole("button", { name: /^editar$/i })).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole("button", { name: /proponer ajuste/i }))

    expect(screen.getByText(/se envía a revisión de psicopedagogía/i)).toBeInTheDocument()
    // «Vigente desde» is set by psychopedagogy when it confirms; no switch-off either.
    expect(screen.queryByLabelText(/vigente desde/i)).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/requiere aprobación externa/i)).not.toBeInTheDocument()
    // «Origen» is psychopedagogy's to write.
    expect(screen.queryByLabelText(/^origen$/i)).not.toBeInTheDocument()

    await userEvent.type(screen.getByLabelText(/nombre del ajuste/i), "Más tiempo en escritos")
    await userEvent.type(screen.getByLabelText(/descripción/i), "Media hora extra")
    await userEvent.type(screen.getByLabelText(/área de enfoque/i), "Escritura")
    await userEvent.click(screen.getByLabelText(/^tipo de ajuste$/i))
    await userEvent.click(await screen.findByRole("button", { name: "Acceso" }))

    // Direction picks the review deadline and who reviews it.
    await userEvent.click(screen.getByLabelText(/personas de psicopedagogía/i))
    await userEvent.click(screen.getByRole("button", { name: /enviar a revisión de psicopedagogía/i }))
    expect(await screen.findByText(/elegí hasta cuándo tiene para revisarla/i)).toBeInTheDocument()
    expect(screen.getByText(/elegí al menos una persona/i)).toBeInTheDocument()
    expect(create).not.toHaveBeenCalled()

    await userEvent.type(screen.getByLabelText(/plazo para la revisión/i), "2099-01-15")
    await userEvent.click(await screen.findByRole("checkbox", { name: "Marta Psico" }))
    await userEvent.click(screen.getByRole("button", { name: /enviar a revisión de psicopedagogía/i }))

    expect(create).toHaveBeenCalledWith(3, {
      type: "Más tiempo en escritos",
      description: "Media hora extra",
      focus_area: "Escritura",
      category: "access",
      active: true,
      subject_ids: [],
      assessment_types: [],
      review_due_date: "2099-01-15",
      review_recipients: "people",
      reviewer_ids: [31],
    })
  })

  it("tells direction when nobody in psychopedagogy can review the proposal", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [pendingAccommodation({ id: 5, is_effective: true })]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    vi.spyOn(scheduledFollowUpsApi, "fetchFollowUpCandidates").mockResolvedValue([])
    vi.spyOn(trackingApi, "createAccommodation").mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { errors: { review_recipients: ["No active psychopedagogue."] } } },
    })

    renderPage("director")
    await openTab("Ajustes")
    await userEvent.click(await screen.findByRole("button", { name: /proponer ajuste/i }))
    await userEvent.type(screen.getByLabelText(/nombre del ajuste/i), "Más tiempo en escritos")
    await userEvent.type(screen.getByLabelText(/descripción/i), "Media hora extra")
    await userEvent.type(screen.getByLabelText(/área de enfoque/i), "Escritura")
    await userEvent.click(screen.getByLabelText(/^tipo de ajuste$/i))
    await userEvent.click(await screen.findByRole("button", { name: "Acceso" }))
    await userEvent.type(screen.getByLabelText(/plazo para la revisión/i), "2099-01-15")
    await userEvent.click(screen.getByRole("button", { name: /enviar a revisión de psicopedagogía/i }))

    expect(
      await screen.findByText("No hay personas de Psicopedagogía activas para revisar la propuesta."),
    ).toBeInTheDocument()
  })

  it("hides 'Nuevo ajuste' and 'Editar' from a viewer without clinical access", async () => {
    // A teacher's payload omits the accommodations array entirely — the whole
    // section (and its manage buttons) never renders.
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    expect(screen.queryByRole("button", { name: /nuevo ajuste/i })).not.toBeInTheDocument()
    expect(screen.queryByRole("button", { name: /^editar$/i })).not.toBeInTheDocument()
  })

  it("shows 'Desactivar para una evaluación' only on effective accommodations", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [
      pendingAccommodation({
        id: 1,
        is_effective: true,
      }),
      // Not effective (switched off) → no deactivation action.
      pendingAccommodation({ id: 2, is_effective: false }),
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("director")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    expect(
      screen.getAllByRole("button", { name: /desactivar para una evaluación/i }),
    ).toHaveLength(1)
  })

  // ClickUp 1dfd3mc4bgc (Eitán, 17/11): an accommodation with a linked
  // barrier marks it; without one, nothing is said.
  it("marks the barrier linked to an accommodation in the full list (direction)", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [
      { ...pendingAccommodation({ id: 1, is_effective: true }), barriers: [{ id: 9, label: "Lectura lenta" }] },
      { ...pendingAccommodation({ id: 2, is_effective: true }), barriers: [] },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("director")
    await openTab("Ajustes")

    expect(await screen.findByText("Barrera: Lectura lenta")).toBeInTheDocument()
    expect(screen.getAllByText(/^Barrera:/)).toHaveLength(1)
    expect(screen.queryByText(/Sin barrera/)).not.toBeInTheDocument()
  })

  it("marks the barrier linked to an accommodation in what a teacher sees", async () => {
    const tracking = baseTracking()
    tracking.support_chips = {
      accommodations: [
        {
          id: 1,
          label: "Tiempo extendido 25%",
          starts_on: null,
          subjects: [],
          assessment_types: null,
          barriers: [{ id: 2, label: "Lectura de textos largos" }],
        },
        { id: 3, label: "Calculadora", starts_on: null, subjects: [], assessment_types: null, barriers: [] },
      ],
      barriers: [{ id: 2, label: "Lectura de textos largos" }],
    }
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Ajustes")

    expect(await screen.findByText("Barrera: Lectura de textos largos")).toBeInTheDocument()
    expect(screen.getAllByText(/^Barrera:/)).toHaveLength(1)
    expect(screen.queryByText(/Sin barrera/)).not.toBeInTheDocument()
  })

  it("populates the deactivation select from recent_assessments without an extra fetch", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [
      pendingAccommodation({
        id: 1,
        is_effective: true,
      }),
    ]
    const fetchTracking = vi
      .spyOn(trackingApi, "fetchStudentTracking")
      .mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("director")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    await userEvent.click(screen.getByRole("button", { name: /desactivar para una evaluación/i }))

    await userEvent.click(screen.getByLabelText(/^evaluación$/i))
    // The one recent assessment (Escrita, id 10) is offered — no assessments
    // endpoint is called (there isn't one).
    expect(await screen.findByRole("button", { name: /escrita/i })).toBeInTheDocument()
    // Only the initial mount fetch happened.
    expect(fetchTracking).toHaveBeenCalledTimes(1)
  })

  it("shows a readable message when deactivation is forbidden (not the assessment owner)", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [
      pendingAccommodation({
        id: 1,
        is_effective: true,
      }),
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const forbidden = new AxiosError("Forbidden", "403", undefined, undefined, {
      status: 403,
      statusText: "Forbidden",
      data: {},
      headers: {},
      config: { headers: undefined as never },
    })
    const deactivate = vi
      .spyOn(trackingApi, "deactivateAccommodationForAssessment")
      .mockRejectedValue(forbidden)

    renderPage("psychopedagogue")
    await openTab("Ajustes")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    await userEvent.click(screen.getByRole("button", { name: /desactivar para una evaluación/i }))
    await userEvent.click(screen.getByLabelText(/^evaluación$/i))
    await userEvent.click(await screen.findByRole("button", { name: /escrita/i }))
    await userEvent.type(screen.getByLabelText(/motivo/i), "La evaluación es oral")
    await userEvent.click(screen.getByRole("button", { name: /^desactivar$/i }))

    expect(deactivate).toHaveBeenCalledWith(1, {
      assessment_id: 10,
      reason: "La evaluación es oral",
    })
    expect(
      await screen.findByText(/solo el docente responsable de esa evaluación/i),
    ).toBeInTheDocument()
  })

  it("creates a comment and reloads the comment list", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    const fetchComments = vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const createComment = vi
      .spyOn(trackingApi, "createStudentComment")
      .mockResolvedValue({
        id: 9,
        author_id: 1,
        commentable_type: "Student",
        commentable_id: 3,
        content: "Nueva observación",
        categories: [],
        visible_to: null,
        author_only: false,
        created_at: "2026-08-20T10:00:00+00:00",
      })

    renderPage("teacher")
    await openTab("Observaciones")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    await userEvent.type(screen.getByLabelText(/nuevo comentario/i), "Nueva observación")
    await userEvent.click(screen.getByRole("button", { name: /comentar/i }))

    expect(createComment).toHaveBeenCalledWith(3, { content: "Nueva observación" })
    // loadComments runs once on mount and again after creating.
    expect(fetchComments).toHaveBeenCalledTimes(2)
  })

  it("shows the comment trend mark when the server sends it, and nothing when it is absent", async () => {
    const tracking = baseTracking()
    tracking.comment_trends = [
      { category_id: 3, category_name: "Social", count: 4, authors: 3, days: 21 },
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("psychopedagogue")

    expect(
      await screen.findByText(/tendencia: 4 comentarios de «social» de 3 personas en 21 días/i),
    ).toBeInTheDocument()
  })

  it("shows the private-notes signal only when the server sends it for this viewer", async () => {
    const tracking = baseTracking()
    tracking.private_notes_signal = true
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    const { unmount } = renderPage("teacher")
    expect(
      await screen.findByText(/tenés varias notas privadas sobre este alumno en una categoría en este período/i),
    ).toBeInTheDocument()
    unmount()

    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue({
      ...baseTracking(),
      private_notes_signal: false,
    })
    renderPage("teacher")
    await screen.findByText("Perfil del alumno — Juan Pérez")
    expect(screen.queryByText(/notas privadas/i)).not.toBeInTheDocument()
  })

  it("offers «Compartir con» on each observation to psychopedagogy only, and lists shared extracts", async () => {
    const comment = {
      id: 9,
      author_id: 2,
      commentable_type: "Student",
      commentable_id: 3,
      content: "Observación reservada",
      categories: [],
      visible_to: ["psychopedagogue" as const],
      author_only: false,
      created_at: "2026-08-20T10:00:00+00:00",
    }
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([comment])

    const { unmount } = renderPage("psychopedagogue")
    await openTab("Observaciones")
    expect(await screen.findByRole("button", { name: "Compartir con" })).toBeInTheDocument()
    unmount()

    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([{ ...comment, visible_to: null }])
    vi.spyOn(trackingApi, "fetchStudentCommentShares").mockResolvedValue([
      { id: 1, student_id: 3, author_id: 2, content: "Extracto para vos", created_at: "2026-08-21T10:00:00+00:00" },
    ])
    renderPage("teacher")
    await openTab("Observaciones")
    expect(await screen.findByText("Extracto para vos")).toBeInTheDocument()
    expect(screen.getByText("Extracto compartido por Psicopedagogía")).toBeInTheDocument()
    expect(screen.queryByRole("button", { name: "Compartir con" })).not.toBeInTheDocument()
  })

  it("does not show a trend mark to a teacher (the field is absent)", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")

    await screen.findByText("Perfil del alumno — Juan Pérez")
    expect(screen.queryByText(/tendencia:/i)).not.toBeInTheDocument()
  })

  it("shows the seven profile tabs, the team summary and support chips that lead to Ajustes (teacher)", async () => {
    const tracking = baseTracking()
    tracking.team_summary = {
      strengths: "Buena comprensión oral.",
      difficulties: "Leer textos largos.",
      adjustments: "Tiempo extendido 25%.",
      confirmed_at: "2026-09-01T10:00:00+00:00",
    }
    tracking.support_chips = {
      accommodations: [
        { id: 1, label: "Tiempo extendido 25%", starts_on: null, subjects: [], assessment_types: null },
      ],
      barriers: [{ id: 2, label: "Lectura de textos largos" }],
    }
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")

    // Six tabs; «Cruces» (ClickUp 1dfd3mc4bgp) is left out for a teacher with
    // no indicator open to them (Eitán, 05/12).
    expect(await screen.findAllByRole("tab")).toHaveLength(6)
    expect(screen.queryByRole("tab", { name: "Cruces" })).not.toBeInTheDocument()
    expect(screen.getByText("Buena comprensión oral.")).toBeInTheDocument()
    // The old big "Ajustes vigentes"/"Barreras activas" stat cards are gone.
    expect(screen.queryByText("Barreras activas")).not.toBeInTheDocument()
    // A teacher cannot edit the summary.
    expect(screen.queryByRole("button", { name: /editar resumen/i })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole("button", { name: "Lectura de textos largos" }))
    expect(screen.getByRole("tab", { name: "Ajustes" })).toHaveAttribute("aria-selected", "true")
    // Read-only list of names, no clinical controls.
    expect(screen.getByText("Tiempo extendido 25%")).toBeInTheDocument()
    expect(screen.queryByRole("button", { name: /nuevo ajuste/i })).not.toBeInTheDocument()
  })

  it("lets psychopedagogy write and confirm the team summary", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const save = vi.spyOn(trackingApi, "updateTeamSummary").mockResolvedValue({
      strengths: "Fuerte",
      difficulties: "Cuesta",
      adjustments: "Ajusta",
      confirmed_at: "2026-10-04T10:00:00+00:00",
    })

    renderPage("psychopedagogue")

    await userEvent.click(await screen.findByRole("button", { name: /escribir resumen/i }))
    await userEvent.type(screen.getByLabelText("Fortalezas"), "Fuerte")
    await userEvent.type(screen.getByLabelText("Qué le cuesta"), "Cuesta")
    await userEvent.click(screen.getByRole("button", { name: /guardar y confirmar/i }))
    expect(screen.getByText(/completá las tres partes/i)).toBeInTheDocument()

    await userEvent.type(screen.getByLabelText("Ajustes"), "Ajusta")
    await userEvent.click(screen.getByRole("button", { name: /guardar y confirmar/i }))

    expect(save).toHaveBeenCalledWith(3, {
      strengths: "Fuerte",
      difficulties: "Cuesta",
      adjustments: "Ajusta",
    })
    expect(await screen.findByText("Cuesta")).toBeInTheDocument()
  })

  // ── ClickUp 86e3dpbwy follow-up: since when and where each support applies ─

  it("shows a teacher each accommodation with since when and in which subjects it applies", async () => {
    const tracking = baseTracking()
    const year = new Date().getFullYear()
    tracking.support_chips = {
      accommodations: [
        {
          id: 1,
          label: "Ortografía no puntúa",
          starts_on: `${year}-04-02`,
          subjects: [
            { id: 7, name: "Idioma Español", deleted: false },
            { id: 8, name: "Literatura", deleted: false },
          ],
          assessment_types: null,
        },
        {
          id: 2,
          label: "Sentarla cerca del pizarrón",
          starts_on: "2025-03-15",
          subjects: [],
          assessment_types: null,
        },
        {
          id: 3,
          label: "Calculadora",
          starts_on: `${year}-05-04`,
          subjects: [{ id: 4, name: "Matemática", deleted: false }],
          assessment_types: ["written", "oral"],
        },
      ],
      barriers: [],
    }
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("teacher")
    await openTab("Ajustes")

    const items = within(await screen.findByRole("list")).getAllByRole("listitem")
    expect(items.map((item) => item.textContent)).toEqual([
      "Ortografía no puntúa — desde el 02/04 — en Idioma Español y Literatura",
      "Sentarla cerca del pizarrón — desde el 15/03/2025 — en todas las materias",
      "Calculadora — desde el 04/05 — en Matemática — solo en escritos y orales",
    ])
    // Never the origin, validator or review date (the server doesn't send them).
    expect(screen.queryByText(/origen|validó|revisión/i)).not.toBeInTheDocument()
  })

  it("shows psychopedagogy the same scope on each accommodation of the full list", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [
      pendingAccommodation({
        is_effective: true,
        starts_on: "2024-04-02",
        subjects: [{ id: 7, name: "Idioma Español", deleted: false }],
      }),
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("psychopedagogue")
    await openTab("Ajustes")

    expect(await screen.findByText("Desde el 02/04/2024 — en Idioma Español")).toBeInTheDocument()
  })

  it("shows a soft-deleted subject of the edited accommodation as «(eliminada)» and lets it be removed", async () => {
    const tracking = baseTracking()
    const accommodation = pendingAccommodation({
      is_effective: true,
      focus_area: "Cálculo",
      subjects: [
        { id: 9, name: "Dibujo", deleted: true },
        { id: 4, name: "Matemática", deleted: false },
      ],
    })
    tracking.accommodations = [accommodation]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const update = vi.spyOn(trackingApi, "updateAccommodation").mockResolvedValue(accommodation)

    renderPage("psychopedagogue")
    await openTab("Ajustes")
    await userEvent.click(await screen.findByRole("button", { name: /^editar$/i }))

    // Not «Todas las materias»: the trigger shows both attached subjects.
    const trigger = await screen.findByLabelText(/materias/i)
    expect(await within(trigger).findByText("Dibujo (eliminada)")).toBeInTheDocument()
    expect(within(trigger).getByText("Matemática")).toBeInTheDocument()
    expect(within(trigger).queryByText("Todas las materias")).not.toBeInTheDocument()

    await userEvent.click(trigger)
    await userEvent.click(await screen.findByRole("button", { name: "Dibujo (eliminada)" }))
    await userEvent.click(screen.getByRole("button", { name: /^guardar$/i }))

    expect(update).toHaveBeenCalledWith(
      accommodation.id,
      expect.objectContaining({ subject_ids: [4] }),
    )
  })

  it("edits «Vigente desde» and deactivates without any end date typed in (the server records the day)", async () => {
    const tracking = baseTracking()
    const accommodation = pendingAccommodation({
      is_effective: true,
      focus_area: "Cálculo",
      starts_on: "2026-03-15",
    })
    tracking.accommodations = [accommodation]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const update = vi.spyOn(trackingApi, "updateAccommodation").mockResolvedValue(accommodation)

    renderPage("psychopedagogue")
    await openTab("Ajustes")
    await userEvent.click(await screen.findByRole("button", { name: /^editar$/i }))

    const startsOn = await screen.findByLabelText(/vigente desde/i)
    expect(startsOn).toHaveValue("2026-03-15")
    expect(screen.getByText(/se completa con el día en que se activa/i)).toBeInTheDocument()
    expect(screen.getByText(/registra el día de hoy como fecha de baja/i)).toBeInTheDocument()
    // No «hasta» / expiry field anywhere.
    expect(screen.queryByLabelText(/hasta|vence|vencimiento/i)).not.toBeInTheDocument()

    await userEvent.clear(startsOn)
    await userEvent.type(startsOn, "2026-03-02")
    await userEvent.click(screen.getByLabelText(/^activa$/i))
    await userEvent.click(screen.getByRole("button", { name: /^guardar$/i }))

    expect(update).toHaveBeenCalledWith(
      accommodation.id,
      expect.objectContaining({ starts_on: "2026-03-02", active: false }),
    )
    expect(update.mock.calls[0][1]).not.toHaveProperty("deactivated_on")
  })

  it("only offers, to deactivate an accommodation, the assessments it applies to", async () => {
    const tracking = baseTracking()
    tracking.recent_assessments = [
      { id: 10, group_id: 1, subject_id: 4, type: "written", variant_number: null, created_at: "2026-08-01T10:00:00+00:00" },
      { id: 11, group_id: 1, subject_id: 4, type: "oral", variant_number: null, created_at: "2026-08-02T10:00:00+00:00" },
      { id: 12, group_id: 1, subject_id: 5, type: "written", variant_number: null, created_at: "2026-08-03T10:00:00+00:00" },
    ]
    tracking.accommodations = [
      pendingAccommodation({
        is_effective: true,
        subjects: [{ id: 4, name: "Matemática", deleted: false }],
        assessment_types: ["written"],
      }),
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])

    renderPage("director")
    await openTab("Ajustes")
    await userEvent.click(await screen.findByRole("button", { name: /desactivar para una evaluación/i }))
    await userEvent.click(screen.getByLabelText(/^evaluación$/i))

    // Only the written Matemática one: not the oral one, not the Ciencias one.
    expect(await screen.findByRole("button", { name: /escrita · /i })).toBeInTheDocument()
    expect(screen.queryByRole("button", { name: /oral · /i })).not.toBeInTheDocument()
    expect(screen.getAllByRole("button", { name: / · / })).toHaveLength(1)
  })

  it("opens the report an accommodation came from, keeping the profile on screen if it fails", async () => {
    const tracking = baseTracking()
    tracking.accommodations = [
      pendingAccommodation({ is_effective: true, origin: "Informe cargado el 24/10/2026", origin_report_id: 12 }),
      pendingAccommodation({ id: 78, type: "Pausas", is_effective: true, origin: "Entrevista" }),
    ]
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(tracking)
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const open = vi.spyOn(reportFiles, "openReportFile").mockImplementation((_id, onError) => onError("No pudimos abrir el archivo."))

    renderPage("director")
    await openTab("Ajustes")

    expect(await screen.findByText(/Origen: Informe cargado el 24\/10\/2026/)).toBeInTheDocument()
    // Only the report-born one links to a file.
    const buttons = screen.getAllByRole("button", { name: "Abrir archivo" })
    expect(buttons).toHaveLength(1)
    await userEvent.click(buttons[0])

    expect(open).toHaveBeenCalledWith(12, expect.any(Function))
    expect(await screen.findByRole("alert")).toHaveTextContent("No pudimos abrir el archivo.")
    // The profile stays on screen (a load error would replace it).
    expect(screen.getByRole("tab", { name: "Ajustes" })).toBeInTheDocument()
  })

  it("shows Psicopedagogía the crossing badge and, in «Cruces», the reading with its rule; a teacher neither", async () => {
    vi.spyOn(trackingApi, "fetchStudentTracking").mockResolvedValue(baseTracking())
    vi.spyOn(trackingApi, "fetchStudentComments").mockResolvedValue([])
    const fetch = vi.spyOn(indicatorViewsApi, "fetchStudentIndicators").mockResolvedValue({
      indicators: [],
      crossings: [
        {
          id: 2,
          name: "Lectura baja",
          reading: "El equipo mira la lectura de cerca.",
          conditions: [{ source: { type: "indicator", id: 5, name: "Lectura" }, operator: "band", value: "Bajo", value_label: null }],
        },
      ],
    })

    const { unmount } = renderPage("psychopedagogue")
    await userEvent.click(await screen.findByRole("button", { name: "Se cumple 1 lectura del colegio" }))
    expect(screen.getByRole("tab", { name: "Cruces" })).toHaveAttribute("aria-selected", "true")
    expect(screen.getByText("«El equipo mira la lectura de cerca.»")).toBeInTheDocument()
    expect(screen.getByText("Se cumplió: Indicador · Lectura en la franja «Bajo».")).toBeInTheDocument()
    expect(fetch).toHaveBeenCalledWith(3)
    unmount()

    fetch.mockResolvedValue({ indicators: [], crossings: null })
    const teacherPage = renderPage("teacher")
    await screen.findAllByRole("tab")
    await waitFor(() => expect(screen.queryByRole("tab", { name: "Cruces" })).not.toBeInTheDocument())
    expect(screen.queryByRole("button", { name: /lectura del colegio/ })).not.toBeInTheDocument()
    teacherPage.unmount()

    // With one indicator opened to teachers, the tab is there, without readings.
    fetch.mockResolvedValue({
      indicators: [
        {
          id: 5,
          name: "Lectura",
          calculation: "raw",
          display_places: ["profile_band"],
          school_year: 2026,
          value: 40,
          band: null,
          bands: [],
          scale: { min: 0, max: 100 },
          population: null,
          group_range: null,
          bell: null,
          timeline: null,
        },
      ],
      crossings: null,
    })
    renderPage("teacher")
    await openTab("Cruces")
    expect(screen.queryByRole("heading", { name: "Lecturas que se cumplen" })).not.toBeInTheDocument()
    expect(await screen.findByRole("article", { name: "Lectura" })).toBeInTheDocument()
  })
})

