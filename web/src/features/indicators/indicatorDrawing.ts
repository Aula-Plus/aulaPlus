import type { ScreeningColor } from "@/types"
import type { Scale } from "./indicatorsApi"

/** Shared geometry and colours of the indicator drawings (IndicatorDisplays). */

/** Band colours as SVG classes (full names so Tailwind generates them). */
export const bandFill: Record<ScreeningColor, string> = {
  red: "fill-red-500",
  orange: "fill-orange-500",
  yellow: "fill-yellow-400",
  green: "fill-green-500",
  blue: "fill-blue-500",
}

export const bandDot: Record<ScreeningColor, string> = {
  red: "bg-red-500",
  orange: "bg-orange-500",
  yellow: "bg-yellow-400",
  green: "bg-green-500",
  blue: "bg-blue-500",
}

export interface DrawnBand {
  name: string
  color: ScreeningColor
  max: number | null
}

export interface Domain {
  min: number
  max: number
}

/** The cuts between bands (every band but the last ends at one). */
export function cutsOf(bands: DrawnBand[]): number[] {
  return bands
    .slice(0, -1)
    .map((band) => band.max)
    .filter((max): max is number => max !== null && !Number.isNaN(max))
}

/** The axis: the scale when there is one, else the data and the cuts, padded. */
export function domainOf(scale: Scale | null, values: number[], bands: DrawnBand[]): Domain {
  if (scale) return { min: scale.min, max: scale.max }
  const all = [...values, ...cutsOf(bands)]
  if (all.length === 0) return { min: 0, max: 1 }
  const low = Math.min(...all)
  const high = Math.max(...all)
  const spread = high - low || 1
  return { min: low - spread * 0.15, max: high + spread * 0.15 }
}
