<?php

namespace App\Enums;

/**
 * Where an indicator is shown (P30-IND-03 «Dónde se ve»; ClickUp 1dfd3mc4bgp):
 *
 * - `profile_*`: the «Cruces» tab of the student file — the band with its
 *   meaning, a bar within the group, a bell curve, a line over time;
 * - `group_*`: the group profile — bars per band, points without names;
 * - `cross_chart`: offered first as an axis of «Gráfico de cruces».
 *
 * What each viewer gets is decided by IndicatorViews (IndicatorPolicy::viewResults).
 */
enum IndicatorDisplayPlace: string
{
    case ProfileBar = 'profile_bar';
    case GroupBandBars = 'group_band_bars';
    case CrossChart = 'cross_chart';
    case ProfileBell = 'profile_bell';
    case ProfileTimeline = 'profile_timeline';
    case ProfileBand = 'profile_band';
    case GroupPoints = 'group_points';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
