<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FahrplanTyp;
use App\Enums\RouteType;
use App\Models\SchedulePeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * **Netzweite Versionsstände** — die erste Auswahl im Anschlusseditor (KURSE §2 K7, „Stand vor
 * Haltestelle", entschieden 08.11.2026).
 *
 * Gepflegt wird Stand für Stand. Solange der Stand nur je Haltestelle gefaltet wurde
 * ({@see StopLinkBoardService}), war nirgends ablesbar, wann einer fertig ist: Die Liste der
 * Haltestellen zählte über die ganze Periode, die Stände gab es erst im Board. Hier wird über
 * **alle** Versionen der Periode, des Fahrplantyps und des Verkehrsmittels gefaltet, deren
 * Fahrten an einer Haltestelle beginnen oder enden. Am Realbestand ergibt das 1 bis 5 Stände.
 *
 * Gezählt wird mit derselben Regel wie am Board ({@see TripLinkValidity::openIn()}). Da sich in
 * einem netzweiten Stand keine beteiligte Version ändert und ein Anschluss nur an den Tagen
 * seiner beiden Versionen gilt, trägt er dort durchgehend oder gar nicht — die Zahl je
 * Haltestelle stimmt mit der des Boards überein.
 */
final class NetworkStandService
{
    public function __construct(
        private readonly TripLinkValidity $validity,
        private readonly VersionStandService $stands,
    ) {}

    /**
     * @param  string|null  $mode  `tram`, `bus` oder `null` für alle
     * @return array<int, array<string, mixed>>
     */
    public function stands(SchedulePeriod $period, FahrplanTyp $typ, ?string $mode): array
    {
        $fahrten = $this->tripSides($period, $typ, $mode);

        $staende = $this->stands->foldFor(array_column($fahrten, 'version_id'), $typ);

        if ($staende === []) {
            return [];
        }

        $kanten = $this->linksFor($fahrten);
        $offenGesamt = 0;

        foreach ($staende as &$stand) {
            $aktiv = array_flip($stand['line_version_ids']);
            $zeitraum = $this->validity->forRanges($stand['ranges']);
            $summe = ['total' => 0];
            $jeGruppe = [];

            foreach ($fahrten as $fahrt) {
                if (! isset($aktiv[$fahrt['version_id']])) {
                    continue;
                }

                $gruppe = $fahrt['stop_group_id'];
                $mittel = $fahrt['mode'];

                // Auch eine fertige Haltestelle gehört in die Liste — sonst wäre „fertig" von
                // „kommt in diesem Stand nicht vor" nicht zu unterscheiden.
                $jeGruppe[$gruppe] ??= ['total' => 0];
                $jeGruppe[$gruppe][$mittel] ??= 0;
                $summe[$mittel] ??= 0;

                if (! $this->validity->openIn($kanten[$fahrt['seite']][$fahrt['id']] ?? [], $zeitraum)) {
                    continue;
                }

                $jeGruppe[$gruppe][$mittel]++;
                $jeGruppe[$gruppe]['total']++;
                $summe[$mittel]++;
                $summe['total']++;
            }

            ksort($jeGruppe);
            $stand['open'] = $summe;
            $stand['stop_groups'] = array_map(
                static fn (int $id, array $offen): array => ['id' => $id, 'open' => $offen],
                array_keys($jeGruppe),
                array_values($jeGruppe),
            );
            $offenGesamt += $summe['total'];
        }
        unset($stand);

        Log::debug('Network stands assembled', [
            'period_id' => $period->id,
            'day_type' => $typ->value,
            'mode' => $mode,
            'trip_sides' => count($fahrten),
            'stand_count' => count($staende),
            'open' => $offenGesamt,
        ]);

        return $staende;
    }

    /**
     * Jede Fahrtseite an einer Haltestelle: die Fahrten, die dort enden (`from`), und die, die
     * dort beginnen (`to`). Eine Fahrt steht zweimal darin, wenn sie an derselben Haltestelle
     * endet **und** beginnt — wie im Board, das sie in beiden Spalten führt.
     *
     * @return array<int, array{id: int, version_id: int, stop_group_id: int, mode: string, seite: string}>
     */
    private function tripSides(SchedulePeriod $period, FahrplanTyp $typ, ?string $mode): array
    {
        $fahrten = [];

        foreach (['last_stop_id' => 'from', 'first_stop_id' => 'to'] as $spalte => $seite) {
            $zeilen = DB::table('consolidated_trips as ct')
                ->join('line_versions as lv', 'lv.id', '=', 'ct.line_version_id')
                ->join('stop_group_members as m', 'm.consolidated_stop_id', '=', 'ct.'.$spalte)
                ->where('lv.period_id', $period->id)
                ->where('lv.day_type', $typ->value)
                ->select(['m.stop_group_id', 'ct.id', 'ct.route_type', 'ct.line_version_id'])
                ->get();

            foreach ($zeilen as $zeile) {
                $mittel = RouteType::modeFor((int) $zeile->route_type);

                if ($mode !== null && $mittel !== $mode) {
                    continue;
                }

                $fahrten[] = [
                    'id' => (int) $zeile->id,
                    'version_id' => (int) $zeile->line_version_id,
                    'stop_group_id' => (int) $zeile->stop_group_id,
                    'mode' => $mittel,
                    'seite' => $seite,
                ];
            }
        }

        return $fahrten;
    }

    /**
     * Die Zeilen je Fahrtseite. Die Versionen aller beteiligten Fahrten — auch der Partner —
     * werden vorab in einem Zug geladen, damit die Gültigkeitsrechnung nicht je Partner
     * einzeln nachfragt.
     *
     * @param  array<int, array{id: int, version_id: int, seite: string}>  $fahrten
     * @return array<string, array<int, array<int, array{0: int|null, 1: int|null}>>>
     */
    private function linksFor(array $fahrten): array
    {
        $kanten = ['from' => [], 'to' => []];
        $ids = ['from' => [], 'to' => []];
        $versionen = [];

        foreach ($fahrten as $fahrt) {
            $ids[$fahrt['seite']][$fahrt['id']] = true;
            $versionen[$fahrt['id']] = $fahrt['version_id'];
        }

        $partner = [];

        foreach (['from' => 'from_trip_id', 'to' => 'to_trip_id'] as $seite => $spalte) {
            foreach (array_chunk(array_keys($ids[$seite]), 5000) as $teil) {
                foreach (DB::table('trip_links')->whereIn($spalte, $teil)->get(['from_trip_id', 'to_trip_id']) as $zeile) {
                    $von = $zeile->from_trip_id === null ? null : (int) $zeile->from_trip_id;
                    $nach = $zeile->to_trip_id === null ? null : (int) $zeile->to_trip_id;
                    $eigene = $seite === 'from' ? $von : $nach;

                    $kanten[$seite][$eigene][] = [$von, $nach];

                    foreach ([$von, $nach] as $id) {
                        if ($id !== null && ! isset($versionen[$id])) {
                            $partner[$id] = true;
                        }
                    }
                }
            }
        }

        foreach (array_chunk(array_keys($partner), 5000) as $teil) {
            foreach (DB::table('consolidated_trips')->whereIn('id', $teil)->get(['id', 'line_version_id']) as $zeile) {
                $versionen[(int) $zeile->id] = (int) $zeile->line_version_id;
            }
        }

        $this->validity->rememberVersions($versionen);

        return $kanten;
    }
}
