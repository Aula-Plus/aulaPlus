import type { RubricScale, RubricScaleLevel } from "@/types"

/** The two readings of a performance chart (PA-088, ClickUp 1dfd3mc6exj). */
export type ChartScale = "rubric" | "numeric"

export const chartScaleLabels: Record<ChartScale, string> = {
  rubric: "Escala de rúbrica",
  numeric: "Nota de 1 a 10",
}

/** A level's name, with the school's number next to it when it is shown. */
export function levelLabel(level: RubricScaleLevel): string {
  return level.numeric_grade != null ? `${level.name} · ${level.numeric_grade}` : level.name
}

/** A level by id within the scales, for tooltips. */
export function findLevel(scales: RubricScale[], levelId: number): RubricScaleLevel | undefined {
  for (const scale of scales) {
    const level = scale.levels.find((candidate) => candidate.id === levelId)
    if (level) return level
  }
  return undefined
}
