import { Link } from "react-router-dom"
import { cn } from "@/lib/utils"
import { MY_ASSESSMENTS_PATH, MY_CLASSES_PATH, NEW_ASSESSMENT_PATH } from "./myWorkApi"

type Section = "classes" | "assessments"
type Tab = "list" | "new"

const TABS: Record<Section, { tab: Tab; to: string; label: string }[]> = {
  classes: [
    { tab: "list", to: MY_CLASSES_PATH, label: "Mis clases" },
    { tab: "new", to: "/nueva-clase", label: "Nueva clase" },
  ],
  assessments: [
    { tab: "list", to: MY_ASSESSMENTS_PATH, label: "Mis evaluaciones" },
    { tab: "new", to: NEW_ASSESSMENT_PATH, label: "Nueva evaluación" },
  ],
}

/**
 * The two tabs of the teacher's «Clases» and «Evaluaciones» entries (ClickUp
 * 1dfd3mc6fjv, delivery 3): the list with its filters, and creating one. Each
 * tab is its own route, so a tab is a link (and the browser's back works).
 */
export function WorkTabs({ section, active }: { section: Section; active: Tab }) {
  return (
    <nav aria-label={section === "classes" ? "Solapas de Clases" : "Solapas de Evaluaciones"} className="flex gap-1 border-b">
      {TABS[section].map((item) => (
        <Link
          key={item.tab}
          to={item.to}
          aria-current={item.tab === active ? "page" : undefined}
          className={cn(
            "-mb-px border-b-2 px-3 py-2 text-sm font-medium",
            item.tab === active
              ? "border-primary text-foreground"
              : "border-transparent text-muted-foreground hover:text-foreground",
          )}
        >
          {item.label}
        </Link>
      ))}
    </nav>
  )
}
