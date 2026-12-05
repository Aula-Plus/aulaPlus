import { render, screen, waitFor, within } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import type { ReactNode } from "react"
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import type { Role } from "@/types"
import { CrossingBadge } from "./CrossingBadge"
import { GroupIndicatorsSection, groupHasCrossingsContent, useGroupIndicators } from "./GroupIndicatorsSection"
import * as api from "./indicatorsApi"
import { IndicatorsPage } from "./IndicatorsPage"
import * as views from "./indicatorViewsApi"
import { StudentCrossingsTab } from "./StudentCrossingsTab"

/**
 * ClickUp 1dfd3mc4bgp, second delivery: the indicator in the student file and
 * the group profile, the crossing reading and badge, the previews of «Dónde
 * se ve» and the grade rule of a subject axis of the chart.
 */

const bands: views.ShownBand[] = [
  { name: "Bajo", color: "red", max: 39, meaning: "El equipo lo mira de cerca este período." },
  { name: "Medio", color: "yellow", max: 59, meaning: "Se vuelve a mirar." },
  { name: "Esperado", color: "green", max: null, meaning: "Sin acción." },
]

const reading: views.StudentIndicator = {
  id: 5,
  name: "Herramienta de lectura",
  calculation: "raw",
  display_places: ["profile_band", "profile_bar", "profile_bell", "profile_timeline"],
  school_year: 2026,
  value: 20,
  band: bands[0],
  bands,
  scale: { min: 0, max: 100 },
  population: null,
  group_range: { min: 20, max: 80, size: 4, group_name: "5.°A" },
  bell: { mean: 46.67, sd: 27.5, population: { kind: "grade_year", label: "5.° de Primaria", size: 6 } },
  timeline: [
    { year: 2025, value: 50, band: "Medio", band_color: "yellow" },
    { year: 2026, value: 20, band: "Bajo", band_color: "red" },
  ],
}

const staffData: views.StudentIndicators = {
  indicators: [reading],
  crossings: [
    {
      id: 2,
      name: "Lectura baja",
      reading: "El equipo mira la lectura de cerca.",
      conditions: [
        { source: { type: "indicator", id: 5, name: "Herramienta de lectura" }, operator: "band", value: "Bajo", value_label: null },
        {
          source: { type: "subject", id: 3, name: "Idioma Español", grades: { rule: "latest", category: null } },
          operator: "level",
          value: 11,
          value_label: "Inicial",
        },
      ],
    },
  ],
}

function withAuth(role: Role, node: ReactNode, path = "/") {
  const value: AuthContextValue = {
    user: { id: 1, name: "Adriana", email: "adriana@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }
  return (
    <AuthContext value={value}>
      <MemoryRouter initialEntries={[path]}>{node}</MemoryRouter>
    </AuthContext>
  )
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("StudentCrossingsTab", () => {
  it("shows Psicopedagogía the reading with the rule that held and each indicator as the school chose", () => {
    render(withAuth("psychopedagogue", <StudentCrossingsTab data={staffData} error={null} onRetry={() => {}} />))

    expect(screen.getByRole("heading", { name: "Lecturas que se cumplen" })).toBeInTheDocument()
    expect(screen.getByText("«El equipo mira la lectura de cerca.»")).toBeInTheDocument()
    expect(
      screen.getByText(
        "Se cumplió: Indicador · Herramienta de lectura en la franja «Bajo» y Calificaciones · Idioma Español (solo la última calificación del año) en el nivel de avance «Inicial».",
      ),
    ).toBeInTheDocument()
    expect(screen.getByRole("link", { name: /Ver la configuración del cruce/ })).toHaveAttribute(
      "href",
      "/indicadores-y-cruces?solapa=cruces",
    )

    const card = screen.getByRole("article", { name: "Herramienta de lectura" })
    expect(within(card).getByText("20")).toBeInTheDocument()
    expect(within(card).getByText(/El equipo lo mira de cerca este período/)).toBeInTheDocument()
    expect(within(card).getByRole("img", { name: /dentro del rango de 5.°A/ })).toBeInTheDocument()
    expect(within(card).getByRole("img", { name: /en la campana/ })).toBeInTheDocument()
    expect(within(card).getByRole("img", { name: /línea en el tiempo/ })).toBeInTheDocument()
    expect(within(card).getByText(/dentro de 5.° de Primaria y año lectivo \(6\)/)).toBeInTheDocument()
  })

  it("never renders readings for a teacher, who only gets what was opened to teachers", () => {
    const { rerender } = render(
      withAuth("teacher", <StudentCrossingsTab data={{ indicators: [], crossings: null }} error={null} onRetry={() => {}} />),
    )
    expect(screen.queryByRole("heading", { name: "Lecturas que se cumplen" })).not.toBeInTheDocument()
    expect(screen.getByText(/todavía no abrieron ningún indicador a los docentes/)).toBeInTheDocument()

    rerender(
      withAuth(
        "teacher",
        <StudentCrossingsTab
          data={{ indicators: [{ ...reading, display_places: ["profile_band"] }], crossings: null }}
          error={null} onRetry={() => {}}
        />,
      ),
    )
    expect(screen.getByRole("article", { name: "Herramienta de lectura" })).toBeInTheDocument()
    expect(screen.queryByText(/Se cumplió/)).not.toBeInTheDocument()
    expect(screen.queryByRole("img")).not.toBeInTheDocument()
  })

  it("says when the student has no datum this year", () => {
    render(
      withAuth(
        "director",
        <StudentCrossingsTab
          data={{ indicators: [{ ...reading, value: null, band: null, group_range: null, bell: null, timeline: [] }], crossings: [] }}
          error={null} onRetry={() => {}}
        />,
      ),
    )
    expect(screen.getByText("Sin dato en 2026")).toBeInTheDocument()
    expect(screen.getByText("Hoy no se cumple ninguna lectura del colegio.")).toBeInTheDocument()
  })
})

/** As the group profile uses it: shown only when there is something, or when it failed. */
function GroupCrossings({ groupId }: { groupId: number }) {
  const { data, error, retry } = useGroupIndicators(groupId)
  if (!groupHasCrossingsContent(data) && !(error && !data)) return null
  return <GroupIndicatorsSection data={data} error={error} onRetry={retry} />
}

describe("GroupIndicatorsSection", () => {
  const groupData: views.GroupIndicators = {
    school_year: 2026,
    indicators: [
      {
        id: 5,
        name: "Herramienta de lectura",
        calculation: "raw",
        display_places: ["group_band_bars", "group_points"],
        scale: { min: 0, max: 100 },
        bands: [
          { ...bands[0], count: 3 },
          { ...bands[1], count: 0 },
          { ...bands[2], count: 1 },
        ],
        group_size: 4,
        students_with_data: 4,
        points: [
          { value: 20, student_id: 11, name: "Ana Pérez" },
          { value: 30, student_id: 12, name: "Bruno Díaz" },
          { value: 35, student_id: 13, name: "Carla Suárez" },
          { value: 80, student_id: 14, name: "Diego Ruiz" },
        ],
      },
    ],
    crossings: { students_count: 3, readings: [{ id: 2, name: "Lectura baja", count: 3 }] },
  }

  it("shows bars per band, points with who each one is on tap and only the count of crossings", async () => {
    vi.spyOn(views, "fetchGroupIndicators").mockResolvedValue(groupData)
    render(withAuth("psychopedagogue", <GroupCrossings groupId={1} />))

    expect(await screen.findByRole("heading", { name: "Indicadores del grupo" })).toBeInTheDocument()
    expect(screen.getByTestId("group-crossings-count")).toHaveTextContent(
      "3 alumnos cumplen alguna lectura del colegio: Lectura baja 3.",
    )
    expect(screen.getByRole("img", { name: /alumnos por franja/ })).toBeInTheDocument()
    expect(screen.getAllByTestId("group-point")).toHaveLength(4)
    expect(screen.getByText("4 de 4 alumnos con dato")).toBeInTheDocument()
    // Hover says who (title) and tap too (Eitán, 04/12).
    expect(screen.getByLabelText("Bruno Díaz")).toBeInTheDocument()
    await userEvent.click(screen.getAllByTestId("group-point")[3])
    expect(screen.getByTestId("group-point-name")).toHaveTextContent("Diego Ruiz")
    // No badge in the group profile.
    expect(screen.queryByText(/^Cruce/)).not.toBeInTheDocument()
  })

  it("renders nothing for a teacher with nothing opened, and no crossing count ever", async () => {
    const fetch = vi.spyOn(views, "fetchGroupIndicators").mockResolvedValue({ school_year: 2026, indicators: [], crossings: null })
    const { container } = render(withAuth("teacher", <GroupCrossings groupId={1} />))
    await waitFor(() => expect(fetch).toHaveBeenCalledWith(1))
    expect(container).toBeEmptyDOMElement()

    fetch.mockResolvedValue({ ...groupData, crossings: null })
    render(withAuth("teacher", <GroupCrossings groupId={2} />))
    expect(await screen.findByRole("heading", { name: "Indicadores del grupo" })).toBeInTheDocument()
    expect(screen.queryByTestId("group-crossings-count")).not.toBeInTheDocument()
  })
})

describe("GroupIndicatorsSection failure", () => {
  it("shows the failure and tries again", async () => {
    const fetch = vi
      .spyOn(views, "fetchGroupIndicators")
      .mockRejectedValueOnce({ isAxiosError: true, response: { status: 500, data: {} } })
      .mockResolvedValue({
        school_year: 2026,
        indicators: [],
        crossings: { students_count: 0, readings: [{ id: 2, name: "Lectura baja", count: 0 }] },
      })
    render(withAuth("director", <GroupCrossings groupId={1} />))

    expect(await screen.findByText("No pudimos cargar los indicadores del grupo.")).toBeInTheDocument()
    await userEvent.click(screen.getByRole("button", { name: "Probar de nuevo" }))
    expect(await screen.findByTestId("group-crossings-count")).toBeInTheDocument()
    expect(screen.queryByRole("alert")).not.toBeInTheDocument()
    expect(fetch).toHaveBeenCalledTimes(2)
  })
})

describe("StudentCrossingsTab failure", () => {
  it("shows the failure with «Probar de nuevo»", async () => {
    const onRetry = vi.fn()
    render(
      withAuth(
        "teacher",
        <StudentCrossingsTab data={null} error={{ kind: "server", status: 500, fieldErrors: {} }} onRetry={onRetry} />,
      ),
    )
    expect(screen.getByText("No pudimos cargar los indicadores del alumno.")).toBeInTheDocument()
    await userEvent.click(screen.getByRole("button", { name: "Probar de nuevo" }))
    expect(onRetry).toHaveBeenCalled()
  })
})

describe("CrossingBadge", () => {
  it("is subtle and says how many readings hold", () => {
    const { rerender } = render(<CrossingBadge count={1} />)
    expect(screen.getByLabelText("Se cumple 1 lectura del colegio")).toHaveTextContent("Cruce")
    rerender(<CrossingBadge count={0} />)
    expect(screen.queryByText("Cruce")).not.toBeInTheDocument()
  })
})

describe("IndicatorsPage · second delivery", () => {
  const catalog: api.IndicatorDataCatalog = {
    school_year: 2026,
    roster_count: 6,
    groups: [{ id: 1, name: "5.°A" }],
    sources: [
      {
        type: "screening",
        id: 9,
        name: "Comprensión lectora",
        scale: { min: 0, max: 100 },
        coverage: 6,
        number_coverage: 6,
        level_coverage: 0,
        latest_year: 2026,
        bands: [],
        levels: [],
        taken_every_year: true,
      },
      {
        type: "subject",
        id: 4,
        name: "Matemática",
        scale: { min: 1, max: 10 },
        coverage: 6,
        number_coverage: 6,
        level_coverage: 0,
        latest_year: 2026,
        bands: [],
        levels: [],
      },
    ],
    assessments: [],
  }

  function renderPage(path: string) {
    return render(withAuth("psychopedagogue", <IndicatorsPage />, path))
  }

  beforeEach(() => {
    vi.spyOn(api, "fetchIndicatorData").mockResolvedValue(catalog)
  })

  it("shows, next to each «Dónde se ve» option, a preview and where it lands, with example data until today's", async () => {
    vi.spyOn(api, "fetchIndicators").mockResolvedValue([])
    vi.spyOn(api, "previewIndicator").mockResolvedValue({
      roster_count: 6,
      students_with_data: 6,
      bands: [
        { name: "Bajo", color: "red", count: 4 },
        { name: "Medio", color: "yellow", count: 0 },
        { name: "Esperado", color: "green", count: 2 },
      ],
      populations: [],
    })
    renderPage("/indicadores-y-cruces?solapa=indicadores")

    await userEvent.click(await screen.findByRole("button", { name: "Nuevo indicador" }))

    // The old «only on the chart for now» note is gone.
    expect(screen.queryByText(/próxima entrega/)).not.toBeInTheDocument()
    expect(screen.queryByText(/hoy solo se ve/i)).not.toBeInTheDocument()

    for (const place of ["profile_bar", "group_band_bars", "cross_chart", "profile_bell", "profile_timeline", "profile_band", "group_points"]) {
      expect(screen.getByTestId(`place-preview-${place}`)).toBeInTheDocument()
    }
    const bars = screen.getByTestId("place-preview-group_band_bars")
    expect(within(bars).getByText(/Perfil del grupo: cuántos alumnos hay en cada franja, sin nombres/)).toBeInTheDocument()
    expect(within(bars).getByText("Datos de ejemplo.")).toBeInTheDocument()
    expect(within(screen.getByTestId("place-preview-profile_bell")).getByText(/Ficha del alumno, solapa Cruces/)).toBeInTheDocument()

    // Checking an option highlights its preview.
    const groupPoints = screen.getByRole("checkbox", { name: "Grupo · puntos sin nombres" })
    expect(screen.getByTestId("place-preview-group_points")).toHaveClass("opacity-60")
    await userEvent.click(groupPoints)
    expect(screen.getByTestId("place-preview-group_points")).not.toHaveClass("opacity-60")

    // With today's data the bars per band use today's counts.
    await userEvent.type(screen.getByLabelText("Nombre"), "Lectura")
    await userEvent.click(screen.getByRole("button", { name: "Agregar dato" }))
    for (const [index, name] of ["Bajo", "Medio", "Esperado"].entries()) {
      await userEvent.type(screen.getByLabelText(`Nombre de la franja ${index + 1}`), name)
    }
    for (const field of screen.getAllByLabelText("Qué significa")) await userEvent.type(field, "Texto.")
    await userEvent.click(screen.getByRole("button", { name: "Ver cómo queda con los datos de hoy" }))
    expect(await within(screen.getByTestId("place-preview-group_band_bars")).findByText("Con los datos de hoy.")).toBeInTheDocument()
    expect(within(screen.getByTestId("place-preview-group_band_bars")).getByText("4")).toBeInTheDocument()
  })

  it("lets a subject axis of the chart choose which grades it reads", async () => {
    const chart = vi.spyOn(api, "fetchChart").mockResolvedValue({
      x: { type: "subject", id: 4, name: "Matemática", grades: { rule: "all", category: null }, kind: "number", scale: { min: 1, max: 10 }, cuts: [], bands: [], levels: [] },
      y: { type: "screening", id: 9, name: "Comprensión lectora", kind: "number", scale: { min: 0, max: 100 }, cuts: [], bands: [], levels: [] },
      points: [],
    })
    renderPage("/indicadores-y-cruces?solapa=grafico")

    await waitFor(() => expect(chart).toHaveBeenCalled())
    await userEvent.selectOptions(screen.getByLabelText("Eje vertical"), "screening:9")
    await userEvent.selectOptions(screen.getByLabelText("Eje horizontal"), "subject:4")
    const rule = await screen.findByLabelText("Qué calificaciones usa el eje horizontal")
    await userEvent.selectOptions(rule, "category_average")
    await userEvent.selectOptions(screen.getByLabelText("Categoría de calificación del eje horizontal"), "oral")

    await waitFor(() =>
      expect(chart).toHaveBeenLastCalledWith(
        { type: "subject", id: 4, grades: { rule: "category_average", category: "oral" } },
        { type: "screening", id: 9 },
        undefined,
      ),
    )
    // A screening axis takes no rule.
    expect(screen.queryByLabelText("Qué calificaciones usa el eje vertical")).not.toBeInTheDocument()
  })
})
