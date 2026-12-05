import { render, screen } from "@testing-library/react"
import { MemoryRouter } from "react-router-dom"
import { describe, expect, it } from "vitest"
import type { AppNotification } from "@/types"
import { NoticeText } from "./NoticeText"

function renderNotice(data: AppNotification["data"]) {
  render(
    <MemoryRouter>
      <NoticeText notice={{ id: "n1", created_at: null, data }} />
    </MemoryRouter>,
  )
}

// Psychopedagogy meetings edited or cancelled (ClickUp 1dfd3mc4bge, delivery 2).
describe("NoticeText for psychopedagogy meetings", () => {
  it("tells whoever was taken out of a meeting what and when, without naming a student", () => {
    renderNotice({
      type: "calendar_event_uninvited",
      event_type: "meeting",
      title: "Reunión con equipo tratante",
      date: "2026-12-10",
      time: "15:30",
      removed_by_id: 2,
      removed_by_name: "Laura Ferrando",
    })
    const text = screen.getByText(/Laura Ferrando te sacó de «Reunión con equipo tratante»/)
    expect(text).toHaveTextContent("a las 15:30. Ya no está en tu calendario.")
    expect(screen.queryByRole("link")).not.toBeInTheDocument()
  })

  it("says a cancelled meeting was cancelled, not deleted", () => {
    renderNotice({
      type: "calendar_event_cancelled",
      event_type: "meeting",
      title: "Sesión individual",
      date: "2026-12-10",
      time: "09:00",
      cancelled_by_id: 2,
      cancelled_by_name: "Laura Ferrando",
    })
    expect(screen.getByText(/Se canceló «Sesión individual»/)).toHaveTextContent(
      "a las 09:00: Laura Ferrando lo canceló. Ya no está en tu calendario.",
    )
  })
})

// PTP/PEI co-responsibility (ClickUp 1dfd3mc4bgc delivery 4, PA-177).
describe("NoticeText for a PTP/PEI", () => {
  it("tells the co-responsible who edited it and links to it", () => {
    renderNotice({
      type: "personal_program_edited",
      action: "edited",
      personal_program_id: 7,
      student_id: 11,
      edited_by_name: "Mariana López",
      student_name: "Tobías Correa",
    })
    expect(screen.getByText(/Mariana López editó el PTP\/PEI de Tobías Correa/)).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Ver el PTP/PEI" })).toHaveAttribute("href", "/ptp-pei/7")
  })

  it("says the teacher was made co-responsible, without naming a student it may no longer see", () => {
    renderNotice({
      type: "personal_program_edited",
      action: "created",
      personal_program_id: 7,
      student_id: 11,
      edited_by_name: "Laura Ferrando",
    })
    expect(screen.getByText(/Laura Ferrando te sumó como corresponsable del PTP\/PEI de un alumno/)).toBeInTheDocument()
  })
})
