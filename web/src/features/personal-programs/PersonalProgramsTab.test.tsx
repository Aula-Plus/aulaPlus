import { render, screen, waitFor } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import { PersonalProgramsTab } from "./PersonalProgramsTab"
import * as api from "./personalProgramsApi"

afterEach(() => {
  vi.restoreAllMocks()
})

describe("PersonalProgramsTab", () => {
  it("lists the school PTP/PEI with their parts and review, and filters by generación", async () => {
    const fetch = vi.spyOn(api, "fetchPersonalPrograms").mockResolvedValue({
      rows: [
        {
          id: 7,
          student: { id: 11, name: "Tobías Correa" },
          group: { id: 1, name: "5°A" },
          type: "support",
          parts: [{ id: 1, subject: { id: 3, name: "Matemática" } }],
          effective_from: "2026-04-20",
          annual_review: { school_year: 2026, reviewed_on: "2026-09-10", reviewed_by: "Laura Ferrando" },
        },
        {
          id: 8,
          student: { id: 12, name: "Emilia Duarte" },
          group: null,
          type: "enrichment",
          parts: [],
          effective_from: "2026-03-10",
          annual_review: null,
        },
      ],
      grades: [{ id: 9, label: "5.°" }],
      schoolYear: 2026,
    })
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <PersonalProgramsTab pickStudent={vi.fn()} />
      </MemoryRouter>,
    )

    expect(await screen.findByText("Tobías Correa")).toBeInTheDocument()
    expect(screen.getByText("Apoyo")).toBeInTheDocument()
    expect(screen.getByText("Enriquecimiento curricular")).toBeInTheDocument()
    expect(screen.getByText(/Laura Ferrando/)).toBeInTheDocument()
    expect(screen.getByText("Sin revisión en 2026")).toBeInTheDocument()
    expect(screen.getAllByRole("link", { name: "Abrir" })[0]).toHaveAttribute("href", "/ptp-pei/7")

    await user.selectOptions(screen.getByLabelText("Generación"), "9")
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith("9"))
  })

  it("starts a new one by picking the student", async () => {
    vi.spyOn(api, "fetchPersonalPrograms").mockResolvedValue({ rows: [], grades: [], schoolYear: 2026 })
    const pick = vi.fn()
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <PersonalProgramsTab pickStudent={pick} />
      </MemoryRouter>,
    )

    expect(await screen.findByText("Todavía no hay PTP/PEI.")).toBeInTheDocument()
    await user.click(screen.getByRole("button", { name: "Nuevo PTP/PEI" }))
    expect(pick).toHaveBeenCalled()
  })
})
