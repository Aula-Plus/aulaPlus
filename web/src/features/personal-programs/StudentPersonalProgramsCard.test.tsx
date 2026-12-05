import { render, screen } from "@testing-library/react"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import { StudentPersonalProgramsCard } from "./StudentPersonalProgramsCard"
import * as api from "./personalProgramsApi"

function renderCard() {
  return render(
    <MemoryRouter>
      <StudentPersonalProgramsCard studentId={11} />
    </MemoryRouter>,
  )
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("StudentPersonalProgramsCard", () => {
  it("lists the student's PTP/PEI the caller may open, with «Nuevo PTP/PEI» for psychopedagogy", async () => {
    vi.spyOn(api, "fetchStudentPersonalPrograms").mockResolvedValue({
      data: [
        {
          id: 7,
          type: "support",
          effective_from: "2026-04-20",
          co_teacher: { id: 5, name: "Mariana López" },
          subjects: ["Matemática"],
          can_update: true,
        },
      ],
      can_create: true,
      co_teacher_options: [],
    })
    renderCard()

    expect(await screen.findByRole("link", { name: "Abrir y editar" })).toHaveAttribute("href", "/ptp-pei/7")
    expect(screen.getByText(/con Mariana López/)).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Nuevo PTP/PEI" })).toHaveAttribute("href", "/ptp-pei/nuevo?alumno=11")
  })

  it("shows nothing to a teacher with no PTP/PEI to open", async () => {
    const fetch = vi
      .spyOn(api, "fetchStudentPersonalPrograms")
      .mockResolvedValue({ data: [], can_create: false, co_teacher_options: [] })
    const { container } = renderCard()

    await vi.waitFor(() => expect(fetch).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })
})
