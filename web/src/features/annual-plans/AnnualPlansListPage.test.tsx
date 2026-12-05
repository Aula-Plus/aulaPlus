import { render, screen, waitFor } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes } from "react-router-dom"
import { beforeEach, describe, expect, it, vi } from "vitest"

import { AnnualPlansListPage } from "./AnnualPlansListPage"
import * as annualPlansApi from "./annualPlansApi"
import type { AnnualPlanSummary } from "./annualPlansApi"

vi.mock("./annualPlansApi", async (importOriginal) => {
  const actual = await importOriginal<typeof import("./annualPlansApi")>()
  return {
    ...actual,
    fetchAnnualPlans: vi.fn(),
    fetchAnnualPlanOptions: vi.fn(),
    createAnnualPlan: vi.fn(),
  }
})
vi.mock("@/features/auth/AuthContext", () => ({
  useAuth: () => ({ user: { id: 1, name: "Ana", email: "a@x.com", roles: ["teacher"], school: { id: 1, name: "Colegio Modelo" } } }),
}))

function summary(overrides: Partial<AnnualPlanSummary> = {}): AnnualPlanSummary {
  return {
    id: 40,
    year: 2026,
    group: { id: 5, name: "5.°A" },
    subject: { id: 3, name: "Lengua" },
    teacher: { id: 1, name: "Ana" },
    framework: { id: 9, name: "Programa 2023" },
    units_count: 0,
    ...overrides,
  }
}

function subjectRefused(message: string) {
  return Object.assign(new Error("422"), {
    isAxiosError: true,
    response: { status: 422, data: { errors: { subject_id: [message] } } },
  })
}

function renderPage() {
  return render(
    <MemoryRouter initialEntries={["/programa-anual"]}>
      <Routes>
        <Route path="/programa-anual" element={<AnnualPlansListPage />} />
        <Route path="/programa-anual/:id" element={<p>Programa abierto</p>} />
      </Routes>
    </MemoryRouter>,
  )
}

async function submitLenguaIn5A(year = "2026") {
  renderPage()
  await userEvent.selectOptions(await screen.findByLabelText("Grupo y materia"), "5:3")
  const yearInput = screen.getByLabelText("Año")
  await userEvent.clear(yearInput)
  await userEvent.type(yearInput, year)
  await userEvent.click(screen.getByRole("button", { name: "Crear programa" }))
}

describe("AnnualPlansListPage, creating a plan", () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(annualPlansApi.fetchAnnualPlanOptions).mockResolvedValue({
      assignments: [{ group_id: 5, group_name: "5.°A", subject_id: 3, subject_name: "Lengua" }],
      frameworks: [{ id: 9, name: "Programa 2023" }],
    })
    vi.mocked(annualPlansApi.fetchAnnualPlans).mockResolvedValue([])
  })

  it("says the plan already exists, with a link to it, without asking the server", async () => {
    vi.mocked(annualPlansApi.fetchAnnualPlans).mockResolvedValue([summary()])
    await submitLenguaIn5A()

    expect(await screen.findByText("Ya tenés el programa Lengua · 5.°A 2026.")).toBeInTheDocument()
    expect(annualPlansApi.createAnnualPlan).not.toHaveBeenCalled()

    await userEvent.click(screen.getByRole("link", { name: "Abrirlo" }))
    expect(screen.getByText("Programa abierto")).toBeInTheDocument()
  })

  it("does not take a plan of another year as the same one", async () => {
    vi.mocked(annualPlansApi.fetchAnnualPlans).mockResolvedValue([summary({ year: 2025 })])
    vi.mocked(annualPlansApi.createAnnualPlan).mockResolvedValue({ id: 41 } as Awaited<
      ReturnType<typeof annualPlansApi.createAnnualPlan>
    >)
    await submitLenguaIn5A()

    await waitFor(() => expect(annualPlansApi.createAnnualPlan).toHaveBeenCalled())
  })

  it("reloads the list when the server refuses the subject, and finds the plan made meanwhile", async () => {
    vi.mocked(annualPlansApi.fetchAnnualPlans).mockResolvedValueOnce([]).mockResolvedValue([summary()])
    vi.mocked(annualPlansApi.createAnnualPlan).mockRejectedValue(
      subjectRefused("There is already an annual plan for this group, subject and year."),
    )
    await submitLenguaIn5A()

    expect(await screen.findByText("Ya tenés el programa Lengua · 5.°A 2026.")).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Abrirlo" })).toHaveAttribute("href", "/programa-anual/40")
    expect(annualPlansApi.fetchAnnualPlans).toHaveBeenCalledTimes(2)
  })

  it("says the teacher does not give the subject when the plan is not there after reloading", async () => {
    vi.mocked(annualPlansApi.createAnnualPlan).mockRejectedValue(
      subjectRefused("You are not assigned to teach this subject in this group."),
    )
    await submitLenguaIn5A()

    expect(
      await screen.findByText("No das Lengua en 5.°A. Dirección asigna las materias desde Grupos."),
    ).toBeInTheDocument()
    expect(annualPlansApi.fetchAnnualPlans).toHaveBeenCalledTimes(2)
    expect(screen.queryByText(/Ya tenés/)).not.toBeInTheDocument()
  })

  it("says the year is missing instead of offering to try again", async () => {
    vi.mocked(annualPlansApi.createAnnualPlan).mockRejectedValue(
      Object.assign(new Error("422"), {
        isAxiosError: true,
        response: { status: 422, data: { errors: { year: ["The year field is required."] } } },
      }),
    )
    renderPage()
    await userEvent.selectOptions(await screen.findByLabelText("Grupo y materia"), "5:3")
    await userEvent.clear(screen.getByLabelText("Año"))
    await userEvent.click(screen.getByRole("button", { name: "Crear programa" }))

    expect(await screen.findByText("Escribí el año del programa, entre 2000 y 2100.")).toBeInTheDocument()
    expect(screen.queryByText(/Probá de nuevo/)).not.toBeInTheDocument()
  })

  it("offers «Probar de nuevo» on our failure and repeats the same request", async () => {
    vi.mocked(annualPlansApi.createAnnualPlan)
      .mockRejectedValueOnce(Object.assign(new Error("500"), { isAxiosError: true, response: { status: 500 } }))
      .mockResolvedValueOnce({ id: 41 } as Awaited<ReturnType<typeof annualPlansApi.createAnnualPlan>>)
    await submitLenguaIn5A()

    expect(await screen.findByText("Algo falló de nuestro lado.")).toBeInTheDocument()
    await userEvent.click(screen.getByRole("button", { name: "Probar de nuevo" }))

    expect(await screen.findByText("Programa abierto")).toBeInTheDocument()
    expect(annualPlansApi.createAnnualPlan).toHaveBeenLastCalledWith(
      expect.objectContaining({ group_id: 5, subject_id: 3, year: 2026 }),
    )
  })
})
