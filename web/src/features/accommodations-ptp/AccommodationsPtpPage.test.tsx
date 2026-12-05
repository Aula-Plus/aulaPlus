import { render, screen, within } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import * as groupsApi from "@/features/groups/groupsApi"
import * as trackingApi from "@/features/tracking/trackingApi"
import * as reportFiles from "@/features/reports/openReportFile"
import type { AccommodationInboxRow, Role } from "@/types"
import * as ptpApi from "./accommodationsPtpApi"
import * as personalProgramsApi from "@/features/personal-programs/personalProgramsApi"
import { AccommodationsPtpPage } from "./AccommodationsPtpPage"

function row(overrides: Partial<AccommodationInboxRow>): AccommodationInboxRow {
  return {
    id: 1,
    student_id: 10,
    type: "Tiempo extendido 25%",
    category: "access",
    active: true,
    starts_on: "2026-03-15",
    deactivated_on: null,
    subjects: [],
    assessment_types: null,
    description: "En todas las evaluaciones escritas formales.",
    focus_area: "lectura",
    origin: "Registrado por Psicopedagogía",
    origin_report_id: null,
    is_effective: true,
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
    created_at: null,
    updated_at: null,
    inbox_status: "in_force",
    student: { id: 10, name: "Lucía Pereyra" },
    group: { id: 3, name: "2°EMS-A" },
    barriers: [{ id: 7, description: "lectura de textos largos" }],
    confirmed_by_name: "Laura Ferrando",
    ...overrides,
  }
}

function inbox(overrides: Partial<ptpApi.AccommodationInbox> = {}): ptpApi.AccommodationInbox {
  return {
    to_do: [],
    report_proposals: [],
    students_status: "in_force",
    students: [],
    meta: { current_page: 1, last_page: 1, total: 0 },
    ...overrides,
  }
}

function renderPage(role: Role, path = "/ajustes-y-ptp") {
  const value: AuthContextValue = {
    user: { id: 1, name: "Laura", email: "laura@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }
  return render(
    <AuthContext value={value}>
      <MemoryRouter initialEntries={[path]}>
        <AccommodationsPtpPage />
      </MemoryRouter>
    </AuthContext>,
  )
}

describe("AccommodationsPtpPage", () => {
  afterEach(() => vi.restoreAllMocks())

  it("puts what is pending under «Te toca» and opens the detail to confirm, return or reject (PA-144)", async () => {
    const user = userEvent.setup()
    vi.spyOn(groupsApi, "fetchGroups").mockResolvedValue([])
    const fetchInbox = vi.spyOn(ptpApi, "fetchAccommodationInbox").mockResolvedValue(
      inbox({
        to_do: [
          row({
            id: 2,
            type: "Consigna de un paso",
            student: { id: 12, name: "Tobías Correa" },
            group: { id: 1, name: "5.°A" },
            inbox_status: "pending",
            review_status: "pending",
            is_effective: false,
            proposed_as: "teacher",
            proposed_by_name: "Carolina Ledesma",
            observation: "En fracciones, pudo resolver cuando recibió un paso por vez.",
            confirmed_by_name: null,
            barriers: [],
          }),
        ],
        report_proposals: [
          {
            report_id: 4,
            student: { id: 11, name: "Tomás Ibarra" },
            group: { id: 5, name: "1°EMS-A" },
            uploaded_on: "2026-11-10",
            pending_count: 2,
          },
        ],
      }),
    )

    renderPage("psychopedagogue")

    expect(await screen.findByRole("heading", { name: "Te toca" })).toBeInTheDocument()
    expect(screen.getByText("Tobías Correa · 5.°A")).toBeInTheDocument()
    expect(screen.getByText(/Carolina Ledesma sugirió «Consigna de un paso»/)).toBeInTheDocument()
    expect(screen.getByText(/pudo resolver cuando recibió un paso por vez/)).toBeInTheDocument()
    // The actions live in the detail.
    expect(screen.queryByRole("button", { name: "Confirmar" })).not.toBeInTheDocument()
    await user.click(screen.getByRole("button", { name: "Revisar propuesta" }))
    expect(screen.getByRole("button", { name: "Confirmar" })).toBeInTheDocument()
    expect(screen.getByRole("button", { name: "Devolver para corregir" })).toBeInTheDocument()
    expect(screen.getByRole("button", { name: "Rechazar" })).toBeInTheDocument()

    // A report waiting: date and count, reviewed in the file.
    expect(screen.getByText(/ajustes por revisar/)).toBeInTheDocument()
    expect(screen.getByText(/Aula\+ interpretó 2 ajustes posibles/)).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Revisar en la ficha" })).toHaveAttribute("href", "/alumnos/11/seguimiento")
    expect(fetchInbox).toHaveBeenCalledWith({})
  })

  it("lists the accommodations in force per student, opening on tap with origin, report and barrier", async () => {
    const user = userEvent.setup()
    vi.spyOn(groupsApi, "fetchGroups").mockResolvedValue([])
    vi.spyOn(ptpApi, "fetchAccommodationInbox").mockResolvedValue(
      inbox({
        students: [
          {
            student: { id: 10, name: "Lucía Pereyra" },
            group: { id: 3, name: "2°EMS-A" },
            count: 2,
            accommodations: [
              row({ origin_report_id: 8, origin: "Informe psicopedagógico" }),
              // In force without a linked barrier: its line says nothing about one.
              row({ id: 3, type: "Usar calculadora", origin: null, confirmed_by_name: null, barriers: [] }),
            ],
          },
        ],
      }),
    )
    const openReport = vi.spyOn(reportFiles, "openReportFile").mockImplementation(() => {})

    renderPage("psychopedagogue")

    expect(await screen.findByText("No tenés nada pendiente.")).toBeInTheDocument()
    expect(screen.getByRole("heading", { name: "Vigentes por alumno" })).toBeInTheDocument()
    const studentRow = screen.getByRole("button", { name: /Lucía Pereyra · 2°EMS-A/ })
    expect(studentRow).toHaveTextContent("2 ajustes")
    expect(screen.queryByText("Usar calculadora")).not.toBeInTheDocument()

    await user.click(studentRow)

    expect(studentRow).toHaveAttribute("aria-expanded", "true")
    expect(screen.getByText("Usar calculadora")).toBeInTheDocument()
    expect(screen.getByText(/Origen: Informe psicopedagógico/)).toBeInTheDocument()
    expect(screen.getByText(/Confirmó Laura Ferrando/)).toBeInTheDocument()
    expect(screen.getAllByText(/Barrera:/)).toHaveLength(1)
    expect(screen.queryByText(/Sin barrera/)).not.toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Abrir la ficha" })).toHaveAttribute("href", "/alumnos/10/seguimiento")

    await user.click(screen.getByRole("button", { name: "Abrir informe" }))
    expect(openReport).toHaveBeenCalledWith(8, expect.any(Function))
  })

  it("switches an accommodation off from the inbox", async () => {
    const user = userEvent.setup()
    vi.spyOn(groupsApi, "fetchGroups").mockResolvedValue([])
    vi.spyOn(ptpApi, "fetchAccommodationInbox").mockResolvedValue(
      inbox({
        students: [{ student: { id: 10, name: "Lucía Pereyra" }, group: null, count: 1, accommodations: [row({})] }],
      }),
    )
    const update = vi.spyOn(trackingApi, "updateAccommodation").mockResolvedValue(row({ active: false }))

    renderPage("psychopedagogue")

    await user.click(await screen.findByRole("button", { name: /Lucía Pereyra/ }))
    await user.click(screen.getByRole("button", { name: "Dar de baja" }))
    const dialog = await screen.findByRole("dialog")
    await user.click(within(dialog).getByRole("button", { name: "Dar de baja" }))

    expect(update).toHaveBeenCalledWith(1, expect.objectContaining({ active: false, category: "access" }))
  })

  it("marks this year's review from «Revisión anual»", async () => {
    const user = userEvent.setup()
    vi.spyOn(ptpApi, "fetchAnnualReviews").mockResolvedValue({
      schoolYear: 2026,
      rows: [
        {
          student: { id: 12, name: "Manuel Piñeiro" },
          group: { id: 5, name: "1°EMS-A" },
          accommodations_in_force_count: 1,
          last_review: null,
          reviewed_this_year: false,
        },
        {
          student: { id: 10, name: "Lucía Pereyra" },
          group: { id: 3, name: "2°EMS-A" },
          accommodations_in_force_count: 3,
          last_review: { reviewed_on: "2026-06-18", reviewed_by_name: "Laura Ferrando", school_year: 2026 },
          reviewed_this_year: true,
        },
      ],
    })
    const mark = vi.spyOn(ptpApi, "markAnnualReview").mockResolvedValue({
      reviewed_on: "2026-11-15",
      reviewed_by_name: "Laura Ferrando",
      school_year: 2026,
    })

    renderPage("psychopedagogue", "/ajustes-y-ptp?solapa=revision-anual")

    expect(screen.getByRole("tab", { name: "Revisión anual" })).toHaveAttribute("aria-selected", "true")
    expect(await screen.findByText("Nunca")).toBeInTheDocument()
    expect(screen.getAllByText(/· Laura Ferrando$/)).toHaveLength(1)

    await user.click(screen.getByRole("button", { name: "Marcar revisado hoy" }))

    expect(mark).toHaveBeenCalledWith(12)
    expect(await screen.findAllByText(/· Laura Ferrando$/)).toHaveLength(2)
    expect(screen.queryByRole("button", { name: "Marcar revisado hoy" })).not.toBeInTheDocument()
  })

  it("has a «PTP/PEI» tab, apart from the accommodations (ClickUp 1dfd3mc4bgc delivery 4)", async () => {
    const list = vi.spyOn(personalProgramsApi, "fetchPersonalPrograms").mockResolvedValue({
      rows: [],
      grades: [],
      schoolYear: 2026,
    })

    renderPage("psychopedagogue", "/ajustes-y-ptp?solapa=ptp-pei")

    expect(screen.getByRole("tab", { name: "PTP/PEI" })).toHaveAttribute("aria-selected", "true")
    expect(await screen.findByText("Todavía no hay PTP/PEI.")).toBeInTheDocument()
    expect(list).toHaveBeenCalled()
  })

  it("pages through the students and keeps the filters", async () => {
    vi.spyOn(groupsApi, "fetchGroups").mockResolvedValue([])
    const student = (id: number, name: string) => ({
      student: { id, name },
      group: null,
      count: 1,
      accommodations: [row({ id, student: { id, name } })],
    })
    const fetchInbox = vi
      .spyOn(ptpApi, "fetchAccommodationInbox")
      .mockResolvedValueOnce(inbox({ students: [student(10, "Ana")], meta: { current_page: 1, last_page: 2, total: 26 } }))
      .mockResolvedValueOnce(
        inbox({ students: [student(11, "Segunda página")], meta: { current_page: 2, last_page: 2, total: 26 } }),
      )

    renderPage("psychopedagogue")

    expect(await screen.findByText("Página 1 de 2 (26 alumnos)")).toBeInTheDocument()
    await userEvent.click(screen.getByRole("button", { name: "Siguiente" }))

    expect(await screen.findByText(/Segunda página/)).toBeInTheDocument()
    expect(fetchInbox).toHaveBeenLastCalledWith({ page: 2 })
    expect(screen.getByRole("button", { name: "Siguiente" })).toBeDisabled()
  })

  it("titles the per-student list after the status it shows, and hides it for an open status", async () => {
    vi.spyOn(groupsApi, "fetchGroups").mockResolvedValue([])
    vi.spyOn(ptpApi, "fetchAccommodationInbox").mockResolvedValue(inbox({ students_status: "inactive" }))
    const { unmount } = renderPage("psychopedagogue")
    expect(await screen.findByRole("heading", { name: "De baja por alumno" })).toBeInTheDocument()
    unmount()

    vi.spyOn(ptpApi, "fetchAccommodationInbox").mockResolvedValue(inbox({ students_status: null }))
    renderPage("psychopedagogue")
    expect(await screen.findByText("No tenés nada pendiente.")).toBeInTheDocument()
    expect(screen.queryByRole("heading", { name: /por alumno/ })).not.toBeInTheDocument()
  })

  it.each([
    [
      "teacher",
      "Los ajustes de tus alumnos los ves en la ficha de cada uno y, agregados por tipo, en el perfil del grupo. Para proponer uno, usá «Proponer ajuste» en la ficha.",
    ],
    [
      "director",
      "Los ajustes de cada alumno los ves completos en su ficha. Para proponer uno, usá «Proponer ajuste» en la ficha.",
    ],
  ] as const)("shows %s the usual notice with where they see accommodations, without loading the inbox", (role, text) => {
    const fetchInbox = vi.spyOn(ptpApi, "fetchAccommodationInbox")

    renderPage(role)

    expect(
      screen.getByRole("heading", { level: 1, name: "Esta pantalla no está disponible para tu cuenta" }),
    ).toBeInTheDocument()
    expect(screen.getByText(text)).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Volver al inicio" })).toHaveAttribute("href", "/")
    expect(fetchInbox).not.toHaveBeenCalled()
  })
})
