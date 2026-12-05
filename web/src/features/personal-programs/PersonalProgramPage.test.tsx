import { render, screen, waitFor } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import * as studentsApi from "@/features/students/studentsApi"
import * as subjectsApi from "@/features/subjects/subjectsApi"
import type { Role, Student, Subject } from "@/types"
import { PersonalProgramPage } from "./PersonalProgramPage"
import * as api from "./personalProgramsApi"
import type { PersonalProgram } from "./personalProgramsApi"

const math: Subject = { id: 3, name: "Matemática", short_code: null, color: null }

function program(overrides: Partial<PersonalProgram> = {}): PersonalProgram {
  return {
    id: 7,
    student: { id: 11, name: "Tobías Correa" },
    group: { id: 1, name: "5°A" },
    type: "support",
    effective_from: "2026-04-20",
    co_teacher: { id: 5, name: "Mariana López" },
    participants: "Psicopedagogía y la docente",
    strengths: "Material concreto",
    prioritized_objectives: null,
    attendance_mode: null,
    situation_summary: "Síntesis reservada",
    parts: [
      {
        id: 1,
        subject: { id: 3, name: "Matemática" },
        objectives: "Medios y cuartos",
        contents: "Reparto de un entero",
        strategies: null,
        achievement_indicator: null,
        teacher_notes: null,
      },
    ],
    can: { update: true, manage: true, edit_situation_summary: true },
    co_teacher_options: [{ id: 5, name: "Mariana López" }],
    updated_at: "2026-12-05T10:00:00Z",
    ...overrides,
  }
}

function renderAt(path: string, role: Role) {
  const value: AuthContextValue = {
    user: { id: 1, name: "Laura", email: "laura@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }
  return render(
    <AuthContext value={value}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/ptp-pei/:id" element={<PersonalProgramPage />} />
        </Routes>
      </MemoryRouter>
    </AuthContext>,
  )
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("PersonalProgramPage", () => {
  it("lets psychopedagogy create a PTP/PEI with the co-responsible teacher and a part per subject", async () => {
    vi.spyOn(studentsApi, "fetchStudent").mockResolvedValue({
      id: 11,
      full_name: "Tobías Correa",
      groups: [],
    } as unknown as Student)
    vi.spyOn(api, "fetchStudentPersonalPrograms").mockResolvedValue({
      data: [],
      can_create: true,
      co_teacher_options: [{ id: 5, name: "Mariana López" }],
    })
    vi.spyOn(subjectsApi, "fetchSubjects").mockResolvedValue([math])
    const create = vi.spyOn(api, "createPersonalProgram").mockResolvedValue(program())
    const user = userEvent.setup()
    renderAt("/ptp-pei/nuevo?alumno=11", "psychopedagogue")

    expect(await screen.findByRole("heading", { name: "Nuevo PTP/PEI · Tobías Correa" })).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText("Tipo"), "enrichment")
    await user.selectOptions(screen.getByLabelText("Docente corresponsable"), "5")
    await user.type(screen.getByLabelText("Fortalezas y estilo de aprendizaje"), "Aprende con material concreto")
    await user.type(screen.getByLabelText("Síntesis de la situación"), "Texto reservado")
    await waitFor(() => expect(screen.getByRole("option", { name: "Matemática" })).toBeInTheDocument())
    await user.selectOptions(screen.getByLabelText("Sumar una parte por materia"), "3")
    await user.click(screen.getByRole("button", { name: "Sumar" }))
    await user.type(screen.getByLabelText("Contenidos a dar"), "Fracciones")
    await user.click(screen.getByRole("button", { name: "Crear PTP/PEI" }))

    await waitFor(() => expect(create).toHaveBeenCalled())
    expect(create.mock.calls[0][0]).toMatchObject({
      student_id: 11,
      type: "enrichment",
      co_teacher_id: 5,
      strengths: "Aprende con material concreto",
      situation_summary: "Texto reservado",
      parts: [{ subject_id: 3, contents: "Fracciones", objectives: null }],
    })
  })

  it("says a teacher cannot create one", async () => {
    vi.spyOn(studentsApi, "fetchStudent").mockResolvedValue({ id: 11, full_name: "Tobías", groups: [] } as unknown as Student)
    vi.spyOn(api, "fetchStudentPersonalPrograms").mockResolvedValue({ data: [], can_create: false, co_teacher_options: [] })
    renderAt("/ptp-pei/nuevo?alumno=11", "teacher")

    expect(await screen.findByRole("alert")).toHaveTextContent("Un PTP/PEI lo crea Psicopedagogía.")
  })

  it("lets the co-responsible teacher edit the content, without the summary nor the type, date or teacher", async () => {
    vi.spyOn(api, "fetchPersonalProgram").mockResolvedValue(
      program({
        situation_summary: undefined,
        can: { update: true, manage: false, edit_situation_summary: false },
        co_teacher_options: [],
      }),
    )
    vi.spyOn(subjectsApi, "fetchSubjects").mockResolvedValue([math])
    const save = vi.spyOn(api, "updatePersonalProgram").mockResolvedValue(program())
    const user = userEvent.setup()
    renderAt("/ptp-pei/7", "teacher")

    expect(await screen.findByRole("heading", { name: "PTP/PEI · Tobías Correa" })).toBeInTheDocument()
    expect(screen.queryByText("Síntesis de la situación")).not.toBeInTheDocument()
    expect(screen.getByLabelText("Tipo")).toBeDisabled()
    expect(screen.getByLabelText("Docente corresponsable")).toBeDisabled()
    expect(screen.getByRole("link", { name: "Ficha del alumno" })).toHaveAttribute("href", "/alumnos/11/seguimiento")

    await user.type(screen.getByLabelText(/Lo completa el docente/), "En la unidad 1")
    await user.click(screen.getByRole("button", { name: "Guardar cambios" }))

    await waitFor(() => expect(save).toHaveBeenCalled())
    const input = save.mock.calls[0][1]
    expect(input).not.toHaveProperty("situation_summary")
    expect(input).not.toHaveProperty("type")
    expect(input).not.toHaveProperty("co_teacher_id")
    expect(input.parts?.[0]).toMatchObject({ subject_id: 3, teacher_notes: "En la unidad 1" })
    expect(await screen.findByText("Guardado.")).toBeInTheDocument()
  })

  it("shows direction the summary, read-only and without saving", async () => {
    vi.spyOn(api, "fetchPersonalProgram").mockResolvedValue(
      program({ can: { update: false, manage: false, edit_situation_summary: false }, co_teacher_options: [] }),
    )
    renderAt("/ptp-pei/7", "director")

    expect(await screen.findByLabelText("Síntesis de la situación")).toHaveAttribute("readonly")
    expect(screen.queryByRole("button", { name: "Guardar cambios" })).not.toBeInTheDocument()
  })

  it("says when the PTP/PEI is not available to the account", async () => {
    vi.spyOn(api, "fetchPersonalProgram").mockRejectedValue(
      Object.assign(new Error("403"), { isAxiosError: true, response: { status: 403, data: {} } }),
    )
    renderAt("/ptp-pei/7", "teacher")

    expect(await screen.findByRole("alert")).toHaveTextContent("Este PTP/PEI no está disponible para tu cuenta.")
  })
})
