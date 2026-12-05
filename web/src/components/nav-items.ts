import type { LucideIcon } from "lucide-react"
import {
  Bell,
  BellRing,
  BookOpen,
  BookOpenCheck,
  Building2,
  CalendarRange,
  CalendarDays,
  ChartScatter,
  CalendarCog,
  ClipboardCheck,
  ClipboardList,
  FolderOpen,
  PackageCheck,
  Columns2,
  GraduationCap,
  ListChecks,
  NotebookPen,
  Eye,
  MessageSquare,
  Home,
  Scale,
  TriangleAlert,
  LifeBuoy,
  TrendingUp,
  UserCog,
  Users,
} from "lucide-react"
import type { User } from "@/types"
import {
  canCompareGroups,
  canOpenAccommodationsInbox,
  canOpenIndicators,
  canOpenPsychopedagogySpace,
  canEditScreeningTestDesign,
  canListOwnWork,
  canManageGradesVisibility,
  canManageAlertSettings,
  canManageCurricularStructure,
  canManageCommentSettings,
  canManageSchoolYear,
  canViewOnboarding,
  canManageSubjects,
  canManageUsers,
  canViewOfficialScales,
  canViewAdoptionDashboard,
} from "@/lib/permissions"

export interface NavItem {
  to: string
  label: string
  icon: LucideIcon
  /** Passed to `NavLink` so "/" only matches the index route exactly. */
  end?: boolean
  /** Passes the originating screen to the target (e.g. the support form). */
  passFrom?: boolean
  /**
   * A count shown next to the label (e.g. unread notices on
   * "Notificaciones"). Omitted or 0 means no count is rendered.
   */
  badge?: number
  /**
   * Other paths that also mark this entry as the current one (e.g. «Clases»
   * stays highlighted on its «Nueva clase» tab and on a class).
   */
  activePaths?: string[]
}

export interface NavSection {
  /** Optional section heading, e.g. "Administración". Hidden when the sidebar is collapsed. */
  heading?: string
  items: NavItem[]
}

/**
 * Build the sidebar navigation as data, filtered by role.
 *
 * The role gating here is UX only — it mirrors the backend Policies the same
 * way `web/src/lib/permissions.ts` does, and never decides real access (the
 * server enforces that on every request; see `CLAUDE.md` → "Non-negotiable").
 *
 * A section is only included when it has at least one visible item, so a role
 * never sees an empty section heading.
 */
export function buildNavSections(
  user: User | null,
  { unreadNotices = 0 }: { unreadNotices?: number } = {},
): NavSection[] {
  const sections: NavSection[] = [
    { items: [{ to: "/", label: "Inicio", icon: Home, end: true }] },
    {
      // No heading on purpose: Grupos / Alumnos are first-class entries, not a
      // "Seguimiento" sub-section (product rule — "seguimiento" is not a section).
      // Perfil de grupo / Perfil de alumno open from these lists.
      items: [
        { to: "/clases", label: "Grupos", icon: Users },
        { to: "/alumnos", label: "Alumnos", icon: GraduationCap },
        // Screen 05: comparing whole groups is an institutional reading, so
        // only Psicopedagogía and Dirección get it (P05-DEC-04).
        ...(canCompareGroups(user) ? [{ to: "/comparativa", label: "Comparativa", icon: Columns2 }] : []),
        // Screen 06 — Ajustes y PTP (ClickUp 1dfd3mc4bgc): psychopedagogy's
        // own inbox of every accommodation; nobody else enters (P06-DEC-07).
        ...(canOpenAccommodationsInbox(user)
          ? [{ to: "/ajustes-y-ptp", label: "Ajustes y PTP/PEI", icon: ListChecks }]
          : []),
        // Screen 10 — Espacio de psicopedagogía (ClickUp 1dfd3mc4bge): the
        // team's own space; Dirección gets its limited view, no teacher enters.
        ...(canOpenPsychopedagogySpace(user)
          ? [{ to: "/espacio-psicopedagogia", label: "Espacio de psicopedagogía", icon: NotebookPen }]
          : []),
        // One screen for the alerts that reach the user and their own scheduled
        // follow-ups, for every role (ClickUp 86e3jpzdp / 86e3jdkkr).
        { to: "/alertas", label: "Alertas y seguimientos", icon: TriangleAlert },
        // Screen 12 — Programa anual (ClickUp 1dfd3mc4bg8): the teacher builds
        // their plans; Psicopedagogía and Dirección read every plan.
        ...(user ? [{ to: "/programa-anual", label: "Programa anual", icon: CalendarRange }] : []),
        // «Clases» and «Evaluaciones» (ClickUp 1dfd3mc6fjv, delivery 3): the
        // teacher's two entries, each with two tabs — «Mis clases» / «Nueva
        // clase» and «Mis evaluaciones» / «Nueva evaluación». Creating is a
        // tab, never a loose entry of its own.
        ...(canListOwnWork(user)
          ? [
              {
                to: "/mis-clases",
                label: "Clases",
                icon: BookOpenCheck,
                activePaths: ["/nueva-clase", "/propuesta-de-clase/", "/clase/"],
              },
              {
                to: "/mis-evaluaciones",
                label: "Evaluaciones",
                icon: ClipboardCheck,
                activePaths: ["/nueva-evaluacion"],
              },
            ]
          : []),
        // Screen 19 «Materiales» (ClickUp 1dfd3mc4bgx): every role; what
        // each sees and may do is decided server-side (MaterialPolicy).
        ...(user ? [{ to: "/materiales", label: "Materiales", icon: FolderOpen }] : []),
        // Every role has a Calendar (screen 21); what each sees is decided
        // server-side.
        { to: "/calendario", label: "Calendario", icon: CalendarDays },
        // Every role's own notice history (screen 22, ClickUp 1dfd3mc4bgw).
        // The count is unread notices only (not alerts); it goes away once
        // read.
        { to: "/notificaciones", label: "Notificaciones", icon: Bell, badge: unreadNotices },
        // The screening design screen is for Psicopedagogía and Dirección,
        // who both edit designs (screen 08).
        ...(canEditScreeningTestDesign(user)
          ? [{ to: "/pruebas-de-sondeo/tipos", label: "Screenings", icon: ClipboardList }]
          : []),
        // Screen 30 «Indicadores y cruces», right after the screenings
        // (P30-DEC-01): Psicopedagogía and Dirección only.
        ...(canOpenIndicators(user)
          ? [{ to: "/indicadores-y-cruces", label: "Indicadores y cruces", icon: ChartScatter }]
          : []),
        // Read-only subjects list for everyone but the director (who manages
        // it under Administración): teachers open their subject's program PDF
        // from there (ClickUp 86e3dt6ag).
        ...(user && !canManageSubjects(user)
          ? [{ to: "/materias", label: "Materias", icon: BookOpen }]
          : []),
      ],
    },
    {
      heading: "Administración",
      items: [
        // Staff management is director-only (mirror of UserPolicy).
        ...(canManageUsers(user)
          ? [{ to: "/usuarios", label: "Usuarios y permisos", icon: UserCog }]
          : []),
        // Screen 23 «Colegio y estructura» (offering + planners): director-only
        // (mirror of CurricularOfferingPolicy) — ClickUp 1dfd3mc4bgf.
        ...(canManageCurricularStructure(user)
          ? [{ to: "/colegio", label: "Colegio y estructura", icon: Building2 }]
          : []),
        // Screen 26 «Año y calendario»: direction closes and opens the year
        // (mirror of SchoolYearPolicy) — ClickUp 1dfd3mc4bh7.
        ...(canManageSchoolYear(user)
          ? [{ to: "/administracion/ano-y-calendario", label: "Año y calendario", icon: CalendarCog }]
          : []),
        // Screen 29 «Puesta en marcha»: direction reads how the school's
        // information came in (mirror of SchoolPolicy::viewOnboarding).
        ...(canViewOnboarding(user)
          ? [{ to: "/administracion/puesta-en-marcha", label: "Puesta en marcha", icon: PackageCheck }]
          : []),
        // The subjects catalog is director-only (mirror of SubjectPolicy).
        ...(canManageSubjects(user)
          ? [{ to: "/materias", label: "Materias", icon: BookOpen }]
          : []),
        // Grade visibility for teachers is director-only.
        ...(canManageGradesVisibility(user)
          ? [{ to: "/ajustes/calificaciones", label: "Visibilidad de calificaciones", icon: Eye }]
          : []),
        // Screen 24 «Evaluación y juicios» (Juicios, Evaluaciones, Escalas
        // oficiales): director-only (mirror of SchoolPolicy::viewOfficialScales
        // and ::manageAIInstructions).
        ...(canViewOfficialScales(user)
          ? [{ to: "/administracion/evaluacion-y-juicios", label: "Evaluación y juicios", icon: Scale }]
          : []),
        // Alert conditions and routing: direction and psychopedagogy
        // (mirror of AlertRulePolicy) — ClickUp 86e3jpzcv.
        ...(canManageAlertSettings(user)
          ? [{ to: "/configuracion/alertas", label: "Configurar alertas", icon: BellRing }]
          : []),
        // Comment categories + trend threshold: director-only.
        ...(canManageCommentSettings(user)
          ? [{ to: "/ajustes/comentarios", label: "Comentarios", icon: MessageSquare }]
          : []),
        // The adoption dashboard is director-only.
        ...(canViewAdoptionDashboard(user)
          ? [{ to: "/adopcion", label: "Adopción", icon: TrendingUp }]
          : []),
      ],
    },
    // Fixed item for every role: support / improvement form.
    {
      items: [{ to: "/ayuda", label: "Ayuda y sugerencias", icon: LifeBuoy, passFrom: true }],
    },
  ]

  return sections.filter((section) => section.items.length > 0)
}
