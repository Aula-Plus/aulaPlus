import { cn } from "@/lib/utils"

/**
 * The subtle badge of a student a crossing reaches (P30-DEC-61): only in the
 * student file and in lists with names, and only for Psicopedagogía and
 * Dirección — the data behind it (`/crossings/matches`, the file's
 * `crossings`) is never sent to a teacher. Never in the group profile, which
 * keeps the count.
 */
export function CrossingBadge({ count, className }: { count: number; className?: string }) {
  if (count <= 0) return null
  const text = count === 1 ? "Se cumple 1 lectura del colegio" : `Se cumplen ${count} lecturas del colegio`
  return (
    <span
      title={text}
      aria-label={text}
      className={cn(
        "inline-flex items-center gap-1 rounded-full border border-info/30 px-1.5 py-0 text-[11px] font-normal text-info",
        className,
      )}
    >
      <span aria-hidden="true" className="size-1.5 rounded-full bg-info" />
      Cruce{count > 1 ? ` ×${count}` : ""}
    </span>
  )
}
