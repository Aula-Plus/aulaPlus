import type { Group, Role, User } from "@/types"

/**
 * Client-side role/permission helpers for the SPA.
 *
 * IMPORTANT — this is a UX layer, not a security boundary. The real
 * authorization decision always lives in the backend Policies
 * (`api/app/Policies/*`), enforced server-side and never trusting the client
 * (see `CLAUDE.md` → "Non-negotiable"). These helpers only decide which UI to
 * render (hide a button, hide a field); a helper must never be the reason
 * something is or isn't accessible.
 *
 * All functions are pure: they take `User | null` and never fetch or depend on
 * React context, so they are trivial to test. Each predicate mirrors the
 * **role portion** of the matching backend Policy. The Policies also apply
 * per-record tenant checks (`school_id` via `SchoolScope`) that the frontend
 * cannot and need not reproduce — the SPA only ever sees its own school's data.
 *
 * Kept in sync with `App\Enums\Role` (English identifiers).
 */

/**
 * Roles with automatic, school-wide visibility of groups and students.
 * Mirror of `App\Enums\Role::schoolWideValues()`.
 */
export const SCHOOL_WIDE_ROLES: readonly Role[] = ["director", "psychopedagogue"]

// ── Low-level role helpers ──────────────────────────────────────────────────

/** True when the user holds the given role. */
export function hasRole(user: User | null, role: Role): boolean {
  return user?.roles.includes(role) ?? false
}

/** True when the user holds at least one of the given roles. */
export function hasAnyRole(user: User | null, roles: readonly Role[]): boolean {
  return user?.roles.some((role) => roles.includes(role)) ?? false
}

/** Mirror of `$user->hasRole('director')`. */
export function isDirector(user: User | null): boolean {
  return hasRole(user, "director")
}

/** Mirror of `$user->hasRole('psychopedagogue')`. */
export function isPsychopedagogue(user: User | null): boolean {
  return hasRole(user, "psychopedagogue")
}

/** Mirror of `$user->hasRole('teacher')`. */
export function isTeacher(user: User | null): boolean {
  return hasRole(user, "teacher")
}

/**
 * Director or psychopedagogue. Mirror of
 * `$user->hasAnyRole(Role::schoolWideValues())` — the roles with school-wide
 * access. A teacher is not school-wide staff.
 */
export function isSchoolWideStaff(user: User | null): boolean {
  return hasAnyRole(user, SCHOOL_WIDE_ROLES)
}

// ── Groups ──────────────────────────────────────────────────────────────────

/** Create/edit a Group. Mirror of `GroupPolicy::create`/`update` (role portion): director only. */
export function canManageGroups(user: User | null): boolean {
  return isDirector(user)
}

/** Delete a Group. Mirror of `GroupPolicy::delete` (role portion): director only. */
export function canDeleteGroup(user: User | null): boolean {
  return isDirector(user)
}

// ── Subjects / materias (Sesión 1) ──────────────────────────────────────────

/**
 * Directors manage the school's subject catalog (mirror of SubjectPolicy).
 * UX-only gate — the backend enforces the real rule on every request.
 */
export function canManageSubjects(user: User | null): boolean {
  return isDirector(user)
}

/**
 * «Colegio y estructura» › Oferta curricular and Planificadores (screen 23):
 * director only. Mirror of `CurricularOfferingPolicy::manage`.
 */
export function canManageCurricularStructure(user: User | null): boolean {
  return isDirector(user)
}

/**
 * Directors edit the comment categories and the trend threshold (mirror of
 * CommentCategoryPolicy / CommentTrendSettingsController). UX-only gate.
 */
export function canManageCommentSettings(user: User | null): boolean {
  return isDirector(user)
}

// ── Users / staff management ────────────────────────────────────────────────

/**
 * Manage staff (create, edit, disable, resend invitations). Mirror of
 * `UserPolicy` (role portion): director only. UX-only gate.
 */
export function canManageUsers(user: User | null): boolean {
  return isDirector(user)
}

// ── Students ────────────────────────────────────────────────────────────────

/** Create/edit a Student. Mirror of `StudentPolicy::create`/`update` (role portion): school-wide staff. */
export function canManageStudents(user: User | null): boolean {
  return isSchoolWideStaff(user)
}

/**
 * Delete a Student. Mirror of `StudentPolicy::delete` (role portion):
 * **director only** — note this is narrower than create/edit, which a
 * psychopedagogue may also do.
 */
export function canDeleteStudent(user: User | null): boolean {
  return isDirector(user)
}

/**
 * UX heuristic: whether to show the clinical-profile block in the student form.
 * Mirror of `StudentPolicy::viewClinicalProfile` (role portion): school-wide
 * staff. This does NOT filter data — the sensitive fields already arrive absent
 * from the backend when they don't apply (see `StudentResource`); this only
 * decides whether to render the edit inputs.
 */
export function canViewClinicalProfileUX(user: User | null): boolean {
  return isSchoolWideStaff(user)
}

// ── Assessments (Sesión 10) ─────────────────────────────────────────────────

/**
 * Create/edit an assessment and load its results for a group. Mirror of the
 * two-layered backend rule (docs/prompts/13-evaluaciones-resultados.md §1):
 * `AssessmentPolicy::create` requires the **teacher** role, and the
 * `StoreAssessmentRequest`/`AssessmentResultPolicy` additionally require the
 * teacher to actually lead the target group (`$user->teachesGroup($group)`).
 *
 * The frontend approximates that group-ownership check with the group's
 * `teachers` list (the only teacher↔group link the SPA has). Director and
 * psychopedagogue are intentionally excluded — they get read-only access to
 * scores, they never author assessments. Like every helper here this is UX
 * only; the Controller + Policy remain the security boundary.
 */
export function canManageAssessments(
  user: User | null,
  group: Pick<Group, "teachers"> | null,
): boolean {
  if (!user || !group) {
    return false
  }

  // `teachers` is typed as always-present, but some endpoints omit it (e.g. the
  // group tracking payload). Guard against `undefined.some(...)` so a teacher
  // degrades to read-only instead of white-screening the page.
  return isTeacher(user) && (group.teachers ?? []).some((teacher) => teacher.id === user.id)
}

// ── Forward-looking helpers (Sessions 8 & 9) ────────────────────────────────
// Added now, though nothing uses them yet, so the later sessions import them
// instead of re-deriving the same role logic (same rationale as
// `User::teachesGroup`/`teachesStudent` in `docs/prompts/02-roles-permisos.md` §3).

/**
 * Resolve an alert. Director or psychopedagogue.
 * Mirror of `AlertPolicy::resolve` → `StudentPolicy::viewClinicalProfile`.
 */
export function canResolveAlert(user: User | null): boolean {
  return isSchoolWideStaff(user)
}

/**
 * Configure the school's alert conditions and who each alert type reaches
 * first. Director or psychopedagogue. Mirror of `AlertRulePolicy`.
 */
export function canManageAlertSettings(user: User | null): boolean {
  return isSchoolWideStaff(user)
}

/**
 * Direction (ClickUp 86e3qkwkk) and teachers (ClickUp 1dfd3mc55zu, PA-002)
 * propose accommodations instead of creating them: what they save goes to
 * psychopedagogy's review. Mirror of
 * `AccommodationProposalWorkflow::createsProposals` (someone who is also
 * psychopedagogy creates directly).
 */
export function createsAccommodationProposals(user: User | null): boolean {
  return (isDirector(user) || isTeacher(user)) && !isPsychopedagogue(user)
}

/**
 * A teacher proposing from the student file (ClickUp 1dfd3mc55zu): they don't
 * see the clinical profile, so the proposal goes through its own button and
 * list («Tus propuestas de ajuste»). Mirror of
 * `AccommodationProposalWorkflow::proposerRole` = teacher.
 */
export function proposesAccommodationsAsTeacher(user: User | null): boolean {
  return isTeacher(user) && !isDirector(user) && !isPsychopedagogue(user)
}

/**
 * Edit or switch off an accommodation already in force. Mirror of the
 * confirmed-accommodation half of `AccommodationPolicy::update`:
 * psychopedagogy only (direction reads; it edits only its open proposals).
 */
export function canEditConfirmedAccommodations(user: User | null): boolean {
  return isPsychopedagogue(user)
}

/**
 * Confirm, return or reject a direction proposal. Mirror of
 * `AccommodationPolicy::confirm`/`returnProposal`/`reject`: psychopedagogy only.
 */
export function canReviewAccommodationProposals(user: User | null): boolean {
  return isPsychopedagogue(user)
}

/**
 * Roles allowed to propose a Barrier↔Accommodation link. Mirror of
 * `BarrierPolicy::update` (role portion, reused by
 * `AttachBarrierAccommodationRequest::authorize` — see the request class):
 * teacher and psychopedagogue. **Director is deliberately excluded** here to
 * match the backend Policy (BarrierPolicy explicitly does NOT list director
 * for create/update/delete — see the class docblock).
 */
export function canProposeBarrierAccommodation(user: User | null): boolean {
  return hasAnyRole(user, ["teacher", "psychopedagogue"])
}

/**
 * Validate a barrier↔accommodation link. Director or psychopedagogue, AND the
 * validator must not be the person who proposed it (four-eyes rule). Mirror of
 * `BarrierAccommodationController::validateLink`.
 */
export function canValidateBarrierAccommodation(
  user: User | null,
  proposedById: number,
): boolean {
  return isSchoolWideStaff(user) && user?.id !== proposedById
}

/**
 * View a student's change history ("Ver historial de cambios"). Director or
 * psychopedagogue. Mirror of `StudentPolicy::viewChangeHistory`; the server
 * also drops each entry the viewer could not read in its original place.
 */
export function canViewStudentHistory(user: User | null): boolean {
  return isSchoolWideStaff(user)
}

/**
 * View the adoption dashboard. Director only.
 * Mirror of `SchoolPolicy::viewAdoptionDashboard`.
 */
export function canViewAdoptionDashboard(user: User | null): boolean {
  return isDirector(user)
}

/**
 * Configure how much of other subjects' grades teachers see. Director only.
 * Mirror of `UpdateGradesVisibilityRequest::authorize`.
 */
export function canManageGradesVisibility(user: User | null): boolean {
  return isDirector(user)
}

/**
 * Screen 24 «Evaluación y juicios» (its three tabs, ClickUp 1dfd3mc4bgg and
 * 1dfd3mc4bh6): direction only. Mirror of `SchoolPolicy::viewOfficialScales`,
 * `updateNumericGradeSettings` and `manageAIInstructions`.
 */
export function canViewOfficialScales(user: User | null): boolean {
  return isDirector(user)
}

/**
 * Screen 26 «Año y calendario» (ClickUp 1dfd3mc4bh7): direction only. Mirror
 * of SchoolYearPolicy — UX only.
 */
export function canManageSchoolYear(user: User | null): boolean {
  return isDirector(user)
}

/**
 * Show the create/edit-accommodation UI (docs/prompts/24 §3). Deliberately
 * gated on the SAME roles that may already SEE accommodations
 * (`canViewClinicalProfileUX` → school-wide staff), not on the looser backend
 * `AccommodationPolicy::create`/`update` (which allow any authenticated role /
 * anyone sharing a school).
 *
 * This is a UX decision, not a bug fix: (a) the accommodations section only
 * exists for viewers with clinical access, so offering "create an accommodation"
 * to someone who cannot even see the existing ones makes no sense; (b) it keeps
 * field-level access role-consistent (CLAUDE.md security rule 11). The backend
 * Policy remains the security boundary and is intentionally left untouched —
 * hardening it is not this session's task.
 */
export function canManageAccommodations(user: User | null | undefined): boolean {
  return canViewClinicalProfileUX(user ?? null)
}

// ── Screening tests / pruebas de sondeo (Sesión 17) ─────────────────────────

/**
 * Manage the screening-test module: create a type, author/edit a design, apply
 * a test to a group, load results, and view the code→student roster. Mirror of
 * the role portion shared by `ScreeningTestApplicationPolicy::create`
 * /`viewRoster` and `ScreeningTestResultPolicy::update` — all
 * **psychopedagogy only**. Creating a screening and reading results are
 * also Dirección's: see `canCreateScreeningTest` / `canReadScreeningTestResults`. No helper here ever enables `teacher`: this module
 * has no teacher view at all (docs/prompts/12-frontend-pruebas-de-sondeo.md §3,
 * the same "línea roja" applied to PTP/ajustes in earlier sessions).
 */
export function canManageScreeningTests(user: User | null): boolean {
  return isPsychopedagogue(user)
}

/**
 * Create a new screening («Nuevo screening»). Mirror of
 * `ScreeningTestTypePolicy::create` (role portion): Psicopedagogía and
 * Dirección (ClickUp 86e3dt70g, decision of 24/10).
 */
export function canCreateScreeningTest(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * Read an application's results by code (no names). Mirror of
 * `ScreeningTestApplicationPolicy::viewResults` (role portion): Psicopedagogía
 * and Dirección. Loading and correcting scores, and the code sheet, stay
 * `canManageScreeningTests` (psychopedagogy only).
 */
export function canReadScreeningTestResults(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * Edit a screening's general data and save a new design (screen 08). Mirror
 * of `ScreeningTestTypePolicy::update` / `ScreeningTestDesignPolicy::create`
 * (role portion): Psicopedagogía and Dirección. UX only — the server decides.
 */
export function canEditScreeningTestDesign(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * «Recalcular con el nivel actual» on an applied screening. Mirror of
 * `ScreeningTestApplicationPolicy::recalculate` (role portion): Psicopedagogía
 * and Dirección.
 */
export function canRecalculateScreeningTestApplication(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * "Volver atrás" on the design in force. Mirror of
 * `ScreeningTestDesignPolicy::revert` (role portion): Psicopedagogía and
 * Dirección (decision of 24/10).
 */
export function canRevertScreeningTestDesign(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * Upload and review student reports (and their AI proposals): psychopedagogy
 * only. Mirror of `ReportDocumentPolicy::create` / `::manage`.
 */
export function canManageReports(user: User | null): boolean {
  return isPsychopedagogue(user)
}

/**
 * Direction's switch for the AI reading of reports. Mirror of
 * `UpdateAiReportSettingRequest::authorize`.
 */
export function canManageAiReportSetting(user: User | null): boolean {
  return isDirector(user)
}

/**
 * «Compartir con» on an observation: psychopedagogy only. Mirror of the role
 * portion of `CommentSharePolicy::create` (the server also checks that the
 * observation is readable by the caller and the recipients see the student).
 */
export function canShareComment(user: User | null): boolean {
  return isPsychopedagogue(user)
}

// ── Calendar (screen 21, ClickUp 1dfd3mc4bgh) ───────────────────────────────

/**
 * Create, edit and remove institutional events. Mirror of
 * `CalendarEventPolicy::create` (role portion): Dirección only.
 */
export function canManageInstitutionalEvents(user: User | null): boolean {
  return isDirector(user)
}

/**
 * The «Mis horarios» tab: only teachers have one, and it is private to them.
 * Mirror of `TimetableSlotPolicy::viewAny` (role portion).
 */
export function hasTimetable(user: User | null): boolean {
  return isTeacher(user)
}

/**
 * Screen 05 «Comparativa por año de cursada»: Psicopedagogía and Dirección
 * only (P05-DEC-04). Mirror of `GroupPolicy::compare`.
 */
export function canCompareGroups(user: User | null): boolean {
  return isSchoolWideStaff(user)
}

/**
 * Screen 30 «Indicadores y cruces» (ClickUp 1dfd3mc4bgp): Psicopedagogía and
 * Dirección only (P30-*-01). Mirror of `IndicatorPolicy` / `CrossingPolicy` /
 * `ExternalMeasurePolicy`.
 */
export function canOpenIndicators(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * The crossing readings outside screen 30 — the subtle badge in lists with
 * names and in the student file (ClickUp 1dfd3mc4bgp, P30-DEC-61):
 * Psicopedagogía and Dirección only. Mirror of
 * `CrossingPolicy::viewReadings`; the server never sends them to a teacher.
 */
export function canSeeCrossingReadings(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * Screen 06 «Ajustes y PTP» (ClickUp 1dfd3mc4bgc): only Psicopedagogía enters
 * (P06-DEC-07). Mirror of `AccommodationPolicy::viewInbox`.
 */
export function canOpenAccommodationsInbox(user: User | null): boolean {
  return isPsychopedagogue(user)
}

// ── Classes (screens 14–15) ─────────────────────────────────────────────────

/**
 * Ask the AI for a class (screen 14, ClickUp 86e3jujh0). Mirror of the role
 * portion of `AIProposalPolicy::generateClass`: only teachers — Psicopedagogía
 * and Dirección read and comment proposals, they don't generate classes
 * (P14-DEC-04). The subject check is the server's.
 */
export function canGenerateClasses(user: User | null): boolean {
  return isTeacher(user)
}

/**
 * «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv): teachers only —
 * Psicopedagogía and Dirección see them from the group and the student. The
 * server enforces it (ClassSessionPolicy::listOwn, AssessmentPolicy::listOwn).
 */
export function canListOwnWork(user: User | null): boolean {
  return isTeacher(user)
}

// ── Espacio de psicopedagogía (screen 10, ClickUp 1dfd3mc4bge) ──────────────

/**
 * Enter the space: Psicopedagogía, and Dirección with its limited view (the
 * week's workload, the current companions, that each sheet
 * existed). No teacher enters. Mirror of `PsychopedagogyMeetingPolicy::
 * viewWorkload` / `TherapeuticCompanionPolicy::viewAny` /
 * `MeetingSheetPolicy::viewAny`.
 */
export function canOpenPsychopedagogySpace(user: User | null): boolean {
  return hasAnyRole(user, ["psychopedagogue", "director"])
}

/**
 * The agenda rows, the companions' history, the full sheets and every write in
 * the space: Psicopedagogía only. Mirror of `PsychopedagogyMeetingPolicy::
 * viewAny` / `MeetingSheetPolicy::viewContent`.
 */
export function canWorkInPsychopedagogySpace(user: User | null): boolean {
  return isPsychopedagogue(user)
}

/** Rename and add the school's sheet types. Mirror of `MeetingSheetTypePolicy::create`. */
export function canManageMeetingSheetTypes(user: User | null): boolean {
  return isDirector(user)
}

/**
 * «Subir un recurso propio» in Materiales (screen 19). Mirror of
 * `MaterialPolicy::create`: Docente and Psicopedagogía; Dirección reads.
 */
export function canUploadMaterials(user: User | null): boolean {
  return hasAnyRole(user, ["teacher", "psychopedagogue"])
}

/**
 * Screen 29 «Puesta en marcha»: direction only reads the onboarding record.
 * Mirror of `SchoolPolicy::viewOnboarding`.
 */
export function canViewOnboarding(user: User | null): boolean {
  return isDirector(user)
}
