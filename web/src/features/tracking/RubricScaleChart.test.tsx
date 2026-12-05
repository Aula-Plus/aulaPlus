import React from "react"
import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { afterEach, describe, expect, it, vi } from "vitest"
import type { GroupPerformanceTimeline, RubricScale, StudentPerformanceTimeline } from "@/types"

// Same as the other chart tests: jsdom has no layout, so give the chart a size.
vi.mock("recharts", async (importOriginal) => {
  const actual = await importOriginal<typeof import("recharts")>()
  return {
    ...actual,
    ResponsiveContainer: ({
      children,
    }: {
      children: React.ReactElement<{ width?: number; height?: number }>
    }) => React.cloneElement(children, { width: 800, height: 320 }),
  }
})

import { GroupPerformanceChart } from "./GroupPerformanceChart"
import { StudentPerformanceChart } from "./StudentPerformanceChart"
import * as performanceApi from "./performanceApi"

/*
 * «Escala de rúbrica» (PA-088, ClickUp 1dfd3mc6exj): in Primaria the loaded
 * levels make the vertical axis, with the scale's names and order.
 */

const scale: RubricScale = {
  id: 1,
  name: "ANEP · Primaria",
  levels: [
    // Out of order on purpose: the axis follows `position` (1 = highest).
    { id: 12, name: "Satisfactorio", position: 2, numeric_grade: null },
    { id: 11, name: "Muy bueno", position: 1, numeric_grade: null },
    { id: 13, name: "En proceso", position: 3, numeric_grade: null },
  ],
}

function studentTimeline(overrides: Partial<StudentPerformanceTimeline> = {}): StudentPerformanceTimeline {
  return {
    results: [],
    rubric_results: [
      {
        assessment_id: 4,
        assessment_type: "written",
        administered_at: "2026-04-10",
        scale_id: 1,
        scale_level_id: 12,
        numeric_grade: null,
      },
    ],
    rubric_scales: [scale],
    numeric_grade_shown: true,
    marks: [],
    ...overrides,
  }
}

/** The Y-axis tick labels, top to bottom. */
function yTicks(container: HTMLElement): string[] {
  return Array.from(container.querySelectorAll(".recharts-yAxis-tick-labels .recharts-cartesian-axis-tick-value"))
    .map((tick) => ({ text: tick.textContent ?? "", y: Number(tick.getAttribute("y")) }))
    .sort((a, b) => a.y - b.y)
    .map((tick) => tick.text)
}

describe("rubric axis", () => {
  afterEach(() => vi.restoreAllMocks())

  it("opens a Primaria student's chart on the rubric levels, by name and in the scale's order", async () => {
    vi.spyOn(performanceApi, "fetchStudentPerformanceTimeline").mockResolvedValue(studentTimeline())

    const { container } = render(<StudentPerformanceChart studentId={3} />)

    expect(await screen.findByLabelText("Niveles de ANEP · Primaria")).toBeInTheDocument()
    expect(screen.queryByText("Sin evaluaciones en este rango.")).not.toBeInTheDocument()
    expect(yTicks(container)).toEqual(["Muy bueno", "Satisfactorio", "En proceso"])
    expect(screen.getByLabelText("Escala")).toBeInTheDocument()
  })

  it("puts the school's number next to the level, never as the axis", async () => {
    vi.spyOn(performanceApi, "fetchStudentPerformanceTimeline").mockResolvedValue(
      studentTimeline({
        rubric_scales: [{ ...scale, levels: scale.levels.map((level) => (level.id === 11 ? { ...level, numeric_grade: 9 } : level)) }],
      }),
    )

    const { container } = render(<StudentPerformanceChart studentId={3} />)

    await screen.findByLabelText("Niveles de ANEP · Primaria")
    expect(yTicks(container)).toEqual(["Muy bueno · 9", "Satisfactorio", "En proceso"])
  })

  it("switches back to «Nota de 1 a 10», where the levels do not appear", async () => {
    vi.spyOn(performanceApi, "fetchStudentPerformanceTimeline").mockResolvedValue(studentTimeline())

    render(<StudentPerformanceChart studentId={3} />)
    await screen.findByLabelText("Niveles de ANEP · Primaria")

    await userEvent.click(screen.getByLabelText("Escala"))
    await userEvent.click(await screen.findByRole("button", { name: "Nota de 1 a 10" }))

    expect(await screen.findByText("Sin evaluaciones en este rango.")).toBeInTheDocument()
    expect(screen.queryByLabelText("Niveles de ANEP · Primaria")).not.toBeInTheDocument()
  })

  it("offers no «Nota de 1 a 10» when the school does not show the number, and stays on the levels", async () => {
    vi.spyOn(performanceApi, "fetchStudentPerformanceTimeline").mockResolvedValue(
      studentTimeline({ numeric_grade_shown: false }),
    )

    render(<StudentPerformanceChart studentId={3} />)

    expect(await screen.findByLabelText("Niveles de ANEP · Primaria")).toBeInTheDocument()
    expect(screen.queryByLabelText("Escala")).not.toBeInTheDocument()
    expect(screen.queryByText("Nota de 1 a 10")).not.toBeInTheDocument()
  })

  it("keeps the group's chart on the levels too when the school does not show the number", async () => {
    vi.spyOn(performanceApi, "fetchGroupPerformanceTimeline").mockResolvedValue({
      results: [],
      rubric_results: [
        { assessment_id: 4, assessment_type: "written", administered_at: "2026-04-10", scale_id: 1, scale_level_id: 11, students_count: 2 },
      ],
      rubric_scales: [scale],
      numeric_grade_shown: false,
      marks: [],
    })

    render(<GroupPerformanceChart groupId={5} />)

    expect(await screen.findByLabelText("Niveles de ANEP · Primaria")).toBeInTheDocument()
    expect(screen.queryByLabelText("Escala")).not.toBeInTheDocument()
  })

  it("shows no scale filter outside Primaria and keeps the 1-to-10 chart", async () => {
    vi.spyOn(performanceApi, "fetchStudentPerformanceTimeline").mockResolvedValue(
      studentTimeline({ rubric_results: [], rubric_scales: [] }),
    )

    render(<StudentPerformanceChart studentId={3} />)

    expect(await screen.findByText("Sin evaluaciones en este rango.")).toBeInTheDocument()
    expect(screen.queryByLabelText("Escala")).not.toBeInTheDocument()
  })

  it("draws the group's levels on the same axis, with how many students reached each", async () => {
    const group: GroupPerformanceTimeline = {
      results: [],
      rubric_results: [
        { assessment_id: 4, assessment_type: "written", administered_at: "2026-04-10", scale_id: 1, scale_level_id: 11, students_count: 2 },
        { assessment_id: 4, assessment_type: "written", administered_at: "2026-04-10", scale_id: 1, scale_level_id: 13, students_count: 1 },
      ],
      rubric_scales: [scale],
      marks: [],
    }
    vi.spyOn(performanceApi, "fetchGroupPerformanceTimeline").mockResolvedValue(group)

    const { container } = render(<GroupPerformanceChart groupId={5} />)

    expect(await screen.findByLabelText("Niveles de ANEP · Primaria")).toBeInTheDocument()
    expect(yTicks(container)).toEqual(["Muy bueno", "Satisfactorio", "En proceso"])
    expect(screen.queryByText("Sin evaluaciones en este rango.")).not.toBeInTheDocument()
  })
})
