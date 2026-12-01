import { describe, expect, it } from "vitest"
import { companionSummary, formatDays, formatHours, specificationText } from "./spaceText"

describe("spaceText", () => {
  it("writes the days in week order, joined in Spanish", () => {
    expect(formatDays(["thursday", "tuesday"])).toBe("Martes y jueves")
    expect(formatDays(["friday", "monday", "wednesday"])).toBe("Lunes, miércoles y viernes")
    expect(formatDays(["monday"])).toBe("Lunes")
  })

  it("summarizes a companion with hours and days", () => {
    expect(formatHours(4.5)).toBe("4,5 h")
    expect(companionSummary({ id: 1, name: "Romina Silva", weekly_hours: 6, days: ["tuesday", "thursday"] })).toBe(
      "Romina Silva · 6 h semanales · Martes y jueves",
    )
  })

  it("writes a role row with «Todas» for every subject, and without what the companion does when absent", () => {
    expect(specificationText({ id: 1, subject: null, moment: null, activity: "Apoyo en el aula" })).toBe(
      "Todas: Apoyo en el aula",
    )
    expect(
      specificationText({ id: 2, subject: { id: 4, name: "Matemática" }, moment: "Evaluaciones", activity: "Le lee" }),
    ).toBe("Matemática · Evaluaciones: Le lee")
    expect(specificationText({ id: 2, subject: { id: 4, name: "Matemática" }, moment: "Evaluaciones" })).toBe(
      "Matemática · Evaluaciones",
    )
  })
})
