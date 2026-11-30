import { useCallback, useEffect, useState } from "react";
import { useParams } from "react-router-dom";
import { Users } from "lucide-react";
import { useAuth } from "@/features/auth/AuthContext";
import {
  canManageScreeningTests,
  canRecalculateScreeningTestApplication,
  isSchoolWideStaff,
} from "@/lib/permissions";
import { Badge } from "@/components/ui/badge";
import { EmptyState } from "@/components/ui/empty-state";
import { PageHeader } from "@/components/ui/page-header";
import { ClosedYearNotice } from "@/features/school-year/ClosedYearNotice";
import { RowLink } from "@/components/ui/row-link";
import { SectionCard } from "@/components/ui/section-card";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import type { Comment, CommentCategory, GroupTracking } from "@/types";
import { CommentsPanel } from "./CommentsPanel";
import { GroupAccommodationsSummary } from "./GroupAccommodationsSummary";
import { GroupResourcesCard } from "@/features/resources/GroupResourcesCard";
import { groupUpcomingPath } from "@/features/groups/upcomingApi";
import { GroupOpenAlerts } from "./GroupOpenAlerts";
import { GroupOverdueFollowUps } from "./GroupOverdueFollowUps";
import { GroupPerformanceChart } from "./GroupPerformanceChart";
import * as trackingApi from "./trackingApi";
import type { CommentInput } from "./trackingApi";
import { cn } from "@/lib/utils";

type TabKey =
  | "students"
  | "follow-up"
  | "comments"
  | "accommodations"
  | "evolution"
  | "resources";

// Screen 03 of the living document, with the blocks that exist today (ClickUp
// 1dfd3mc2wwy, Eitán 29/11/2026). «Programa y cobertura» and «Cruces» are not
// built yet, so they are not shown empty. Anything new on this screen goes
// inside a tab.
const TABS: { key: TabKey; label: string }[] = [
  { key: "students", label: "Alumnos" },
  { key: "follow-up", label: "Seguimiento" },
  { key: "comments", label: "Comentarios" },
  { key: "accommodations", label: "Ajustes activos" },
  { key: "evolution", label: "Evolución" },
  { key: "resources", label: "Recursos disponibles" },
];

export function GroupTrackingPage() {
  const { id } = useParams<{ id: string }>();
  const groupId = Number(id);
  const { user } = useAuth();
  // Dirección reaches the applications too, to «Recalcular con el nivel actual».
  const canScreen =
    canManageScreeningTests(user) ||
    canRecalculateScreeningTestApplication(user);
  // Teachers don't get the per-student accommodation flag (the API omits it):
  // a yes/no per name is a roster. They read the aggregate table below.
  const showAccommodations = isSchoolWideStaff(user);

  const [tab, setTab] = useState<TabKey>("students");
  const [tracking, setTracking] = useState<GroupTracking | null>(null);
  const [comments, setComments] = useState<Comment[] | null>(null);
  const [categories, setCategories] = useState<CommentCategory[]>([]);
  const [error, setError] = useState<string | null>(null);

  const loadTracking = useCallback(() => {
    return trackingApi
      .fetchGroupTracking(groupId)
      .then((data) => setTracking(data))
      .catch(() => setError("No pudimos cargar el perfil del grupo."));
  }, [groupId]);

  const loadComments = useCallback(() => {
    return trackingApi
      .fetchGroupComments(groupId)
      .then((data) => setComments(data))
      .catch(() => setComments([]));
  }, [groupId]);

  useEffect(() => {
    loadTracking();
    loadComments();
    trackingApi
      .fetchCommentCategories()
      .then(setCategories)
      .catch(() => setCategories([]));
  }, [loadTracking, loadComments]);

  async function handleCreateComment(input: CommentInput) {
    await trackingApi.createGroupComment(groupId, input);
    await loadComments();
  }

  if (error) {
    return <p className="text-sm text-destructive">{error}</p>;
  }

  if (!tracking) {
    return <p className="text-muted-foreground">Cargando…</p>;
  }

  const { group } = tracking;

  return (
    <div className="grid gap-6">
      <PageHeader
        backTo="/clases"
        backLabel="Volver a grupos"
        title={`Perfil del grupo — ${group.name}`}
      >
        {/* «Seguir» a class or an assessment (PA-124, ClickUp 1dfd3mc56kp). A
            page of its own, never a block of the profile: where it goes inside
            the tabs is still to be decided (Eitán, 29/11/2026). */}
        <RowLink to={groupUpcomingPath(group.id)}>Próximas clases</RowLink>
        <RowLink to={`/clases/${group.id}/evaluaciones`}>Evaluaciones</RowLink>
        {canScreen && (
          <RowLink to={`/clases/${group.id}/pruebas-de-sondeo`}>
            Screenings
          </RowLink>
        )}
      </PageHeader>

      <ClosedYearNotice group={group} />

      <div
        role="tablist"
        aria-label="Secciones del grupo"
        className="flex flex-wrap gap-1 border-b"
      >
        {TABS.map((item) => (
          <button
            key={item.key}
            type="button"
            role="tab"
            id={`tab-${item.key}`}
            aria-selected={tab === item.key}
            aria-controls={`panel-${item.key}`}
            onClick={() => setTab(item.key)}
            className={cn(
              "-mb-px border-b-2 px-3 py-2 text-sm font-medium",
              tab === item.key
                ? "border-primary text-foreground"
                : "border-transparent text-muted-foreground hover:text-foreground",
            )}
          >
            {item.label}
          </button>
        ))}
      </div>

      <div
        role="tabpanel"
        id={`panel-${tab}`}
        aria-labelledby={`tab-${tab}`}
        className="grid gap-6"
      >
        {tab === "students" && (
          <SectionCard title="Alumnos" bare={tracking.students.length > 0}>
            {tracking.students.length === 0 ? (
              <EmptyState icon={Users} message="El grupo no tiene alumnos." />
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead className="pl-6">Nombre</TableHead>
                    <TableHead>Alertas abiertas</TableHead>
                    {showAccommodations && (
                      <TableHead>Ajustes activos</TableHead>
                    )}
                    <TableHead className="pr-6" />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {tracking.students.map((student) => (
                    <TableRow key={student.id}>
                      <TableCell className="pl-6 font-medium">
                        {student.full_name}
                      </TableCell>
                      <TableCell>
                        {student.open_alerts_count > 0 ? (
                          <Badge tone="danger">
                            {student.open_alerts_count}
                          </Badge>
                        ) : (
                          <span className="text-muted-foreground">0</span>
                        )}
                      </TableCell>
                      {showAccommodations && (
                        <TableCell>
                          {student.has_active_accommodations ? "Sí" : "No"}
                        </TableCell>
                      )}
                      <TableCell className="pr-6 text-right">
                        <RowLink to={`/alumnos/${student.id}/seguimiento`}>
                          Ver alumno
                        </RowLink>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
          </SectionCard>
        )}

        {tab === "follow-up" && (
          <>
            <GroupOpenAlerts
              groupId={group.id}
              studentNames={Object.fromEntries(
                tracking.students.map((s) => [s.id, s.full_name]),
              )}
            />

            <GroupOverdueFollowUps groupId={group.id} />
          </>
        )}

        {tab === "comments" && (
          <CommentsPanel
            comments={comments ?? []}
            onCreate={handleCreateComment}
            title="Comentarios del grupo"
            categories={categories}
          />
        )}

        {tab === "accommodations" && (
          <GroupAccommodationsSummary groupId={group.id} />
        )}

        {tab === "evolution" && (
          <GroupPerformanceChart
            groupId={group.id}
            studentCount={tracking.students.length}
          />
        )}

        {tab === "resources" && <GroupResourcesCard groupId={group.id} />}
      </div>
    </div>
  );
}
