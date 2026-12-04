<?php

namespace App\Enums;

/**
 * Which set of unit-planner fields a curricular framework brings (screen 23 ›
 * Planificadores, screen 13). `common` is the base every unit has; the others
 * are the fields an external program asks for (they can be renamed, never
 * removed). Stored as data on `curricular_frameworks.planner_family`, so a new
 * framework is a catalog row, not code (P23-DEC-03).
 *
 * ANEP is configured twice (ClickUp 1dfd3mc4bgf, delivery 2): a framework
 * says `anep`, but its fields, names and visibility live in two planner
 * families, «ANEP · Primaria» (`anep_primary`, 1° a 6° de escuela) and
 * «ANEP · Secundaria» (`anep_secondary`, 7°CB a 3°EMS), and a unit uses the
 * one of its group's education level (see resolvedFor()). `anep` itself is
 * never a planner family of a field.
 */
enum PlannerFamily: string
{
    case Common = 'common';
    case Anep = 'anep';
    case AnepPrimary = 'anep_primary';
    case AnepSecondary = 'anep_secondary';
    case IbMyp = 'ib_myp';
    case IbPyp = 'ib_pyp';
    case Cambridge = 'cambridge';
    // Start with only the common fields; the school adds its own (PO 13/11).
    case Igcse = 'igcse';
    case IbDp = 'ib_dp';

    /** Education levels (keys of `education_levels`) whose units use «ANEP · Secundaria». */
    public const ANEP_SECONDARY_LEVELS = ['lower_secondary', 'upper_secondary'];

    /**
     * The families that hold planner fields, in the order of the
     * configuration screen (every case but the framework-only `anep`).
     *
     * @return list<self>
     */
    public static function plannerFamilies(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $family): bool => $family !== self::Anep));
    }

    /**
     * The planner family whose fields a framework of this family brings to a
     * group of the given education level. ANEP splits by level: Ciclo Básico
     * and Bachillerato use Secundaria; Primaria uses Primaria, and so do
     * Inicial and a group without a level, which have no tab of their own and
     * keep the configuration ANEP had before the split (assumption, ClickUp
     * 1dfd3mc4bgf). Every other family is the same at every level.
     */
    public function resolvedFor(?string $levelKey): self
    {
        if ($this !== self::Anep) {
            return $this;
        }

        return in_array($levelKey, self::ANEP_SECONDARY_LEVELS, true) ? self::AnepSecondary : self::AnepPrimary;
    }
}
