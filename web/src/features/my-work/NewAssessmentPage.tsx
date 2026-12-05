import { useEffect, useState } from "react"
import { Link } from "react-router-dom"
import { EmptyState } from "@/components/ui/empty-state"
import { PageHeader } from "@/components/ui/page-header"
import { SectionCard } from "@/components/ui/section-card"
import { useAuth } from "@/features/auth/AuthContext"
import { fetchGroups } from "@/features/groups/groupsApi"
import { canListOwnWork } from "@/lib/permissions"
import { NoAccessPage } from "@/pages/NoAccessPage"
import type { Group } from "@/types"
import { groupAssessmentsPath } from "./myWorkApi"
import { WorkTabs } from "./WorkTabs"

/**
 * «Nueva evaluación», the second tab of the teacher's «Evaluaciones» entry
 * (ClickUp 1dfd3mc6fjv, delivery 3). Screens 16–17 (a new assessment with the
 * AI) are not built yet (86e3jujh0), so this tab leads to what exists today:
 * an assessment is created in its group's «Evaluaciones». It lists the groups
 * the teacher can load into (the server lists only their own groups and
 * decides who may create — AssessmentPolicy); a group of a closed year that
 * is read-only is left out.
 */
export function NewAssessmentPage() {
  const { user } = useAuth()
  if (!canListOwnWork(user)) return <NoAccessPage />
  return <NewAssessmentGroups />
}

function NewAssessmentGroups() {
  const [groups, setGroups] = useState<Group[] | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    let active = true
    fetchGroups()
      .then((data) => active && setGroups(data.filter((group) => !group.read_only)))
      .catch(() => active && setError(true))
    return () => {
      active = false
    }
  }, [])

  return (
    <div className="grid gap-6">
      <PageHeader title="Evaluaciones" description="Creá una evaluación para uno de tus grupos." />
      <WorkTabs section="assessments" active="new" />

      <SectionCard title="¿Para qué grupo es?">
        {error ? (
          <p role="alert" className="text-sm text-destructive">
            No pudimos cargar tus grupos.
          </p>
        ) : !groups ? (
          <p className="text-sm text-muted-foreground">Cargando…</p>
        ) : groups.length === 0 ? (
          <EmptyState message="No tenés grupos en los que puedas cargar una evaluación." />
        ) : (
          <div className="grid gap-3">
            <p className="text-sm text-muted-foreground">
              Elegí el grupo: la evaluación se crea en las evaluaciones de ese grupo.
            </p>
            <ul className="grid gap-2 sm:grid-cols-2">
              {groups.map((group) => (
                <li key={group.id}>
                  <Link
                    to={groupAssessmentsPath(group.id)}
                    className="flex items-center justify-between gap-3 rounded-md border p-3 text-sm font-medium text-primary underline-offset-2 hover:underline"
                  >
                    <span>{group.name}</span>
                    {group.school_grade && (
                      <span className="font-normal text-muted-foreground">{group.school_grade.label}</span>
                    )}
                  </Link>
                </li>
              ))}
            </ul>
          </div>
        )}
      </SectionCard>
    </div>
  )
}
