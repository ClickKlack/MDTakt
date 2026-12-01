<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\StopGroupOrigin;
use App\Models\ConsolidatedStop;
use App\Models\ConsolidatedStopVersion;
use App\Models\StopGroupMember;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Führt Halte zusammen, die vor der Umbenennungs-Regel (FAHRPLANPERIODEN §5.1, 01.12.2026)
 * doppelt angelegt wurden: alter und neuer Name an derselben Stelle, zwei Identitäten.
 *
 * **Erkennung (Kandidaten):** verschiedener Namensschlüssel, Anker höchstens
 * `MERGE_DISTANCE_METERS` auseinander, und **nacheinander** gesehen — die jüngere zum ersten
 * Mal erst, nachdem die ältere zum letzten Mal da war. Halte, die gleichzeitig im Feed standen
 * („Bördepark Ost" neben „Bördepark Ost, alle Richtungen"), sind nie Kandidaten.
 *
 * Bewusst die Steig-Schwelle statt identischer Koordinaten: Bei einer Haltestelle mit mehreren
 * Steigen (Landgericht, fünf Roh-Halte) hat der Import den neuen Namen an einem Steig als neue
 * Identität angelegt und die Nachbar-Steige über den Namen dort angehängt — deren Anker liegt
 * dann einige Meter neben dem alten. Künftig passiert das nicht mehr (die Umbenennung greift,
 * bevor der neue Name eine Identität hat); für den Altbestand braucht es den Umkreis. Dass
 * er weiter greift als die Import-Regel, ist vertretbar: Zusammengeführt wird nur auf Nennung.
 *
 * **Zuordnung:** je neuer Identität höchstens ein Vorgänger und umgekehrt — der nächstgelegene,
 * bei Gleichstand der zuletzt gesehene (der unmittelbare Vorgänger einer Kette).
 *
 * **Zusammenführung:** Die ältere Identität überlebt und übernimmt Haltezeiten, Fahrt-Enden,
 * Verknüpfungen, die Namens-Historie, den aktuellen Namensschlüssel **und den Anker** der
 * jüngeren — der Anker bestimmt, welcher Steig Name und Lage stellt, und der jüngere passt
 * zum aktuellen Feed. Die Signatur einer Fahrt enthält keine Halte, Versionen und
 * Fingerprints bleiben deshalb unberührt.
 */
final class StopRenameRepairService
{
    /** Dieselbe Schwelle wie die Halte-Dedup (FAHRPLANPERIODEN §5.1). */
    private const MERGE_DISTANCE_METERS = 12.0;

    private const EARTH_RADIUS_METERS = 6371000.0;

    public function __construct(private readonly StopGroupService $stopGroups) {}

    /**
     * Die Kandidatenpaare, nach Erscheinen der neuen Identität sortiert.
     *
     * @return array<int, array{old: ConsolidatedStop, new: ConsolidatedStop, distance: float}>
     */
    public function findPairs(): array
    {
        $halte = ConsolidatedStop::query()->orderBy('id')->get()->all();
        $kandidaten = [];

        foreach ($halte as $alt) {
            foreach ($halte as $neu) {
                if ($alt->id === $neu->id
                    || $alt->name_key === $neu->name_key
                    || ! $neu->first_seen_at->greaterThan($alt->last_seen_at)) {
                    continue;
                }

                $abstand = $this->distance(
                    (float) $alt->anchor_lat, (float) $alt->anchor_lon,
                    (float) $neu->anchor_lat, (float) $neu->anchor_lon,
                );

                if ($abstand <= self::MERGE_DISTANCE_METERS) {
                    $kandidaten[] = ['old' => $alt, 'new' => $neu, 'distance' => $abstand];
                }
            }
        }

        usort($kandidaten, static fn (array $x, array $y): int => $x['distance'] <=> $y['distance']
            ?: $y['old']->last_seen_at <=> $x['old']->last_seen_at
            ?: $x['old']->id <=> $y['old']->id
            ?: $x['new']->id <=> $y['new']->id);

        $paare = [];
        $alsVorgaenger = [];
        $alsNachfolger = [];

        foreach ($kandidaten as $k) {
            if (isset($alsVorgaenger[$k['old']->id]) || isset($alsNachfolger[$k['new']->id])) {
                continue;
            }

            $alsVorgaenger[$k['old']->id] = $alsNachfolger[$k['new']->id] = true;
            $paare[] = $k;
        }

        usort($paare, static fn (array $x, array $y): int => $x['new']->first_seen_at <=> $y['new']->first_seen_at
            ?: $x['new']->id <=> $y['new']->id);

        return $paare;
    }

    /**
     * Führt die Paare zusammen, die einen der genannten Halte enthalten (alte oder neue Id).
     * Bewusst keine Vorgabe „alle": Nicht jede Namensfolge an derselben Stelle ist zweifelsfrei
     * eine Umbenennung (`IKEA SEV` → `IKEA`), das entscheidet ein Mensch je Paar.
     *
     * Mit `$dryRun` läuft alles in einer Transaktion, die am Ende verworfen wird — der Bericht
     * zeigt dann, was ein echter Lauf täte.
     *
     * @param  array<int, int>  $stopIds
     * @return array<int, array{survivor_id: int, absorbed_id: int, distance: float, stop_times: int}>
     */
    public function repair(array $stopIds, bool $dryRun): array
    {
        $bericht = [];
        $gewaehlt = array_flip($stopIds);

        // Kette A → B → C: B ist beim zweiten Paar schon in A aufgegangen.
        $aufgegangenIn = [];
        $wurzel = static function (int $id) use (&$aufgegangenIn): int {
            while (isset($aufgegangenIn[$id])) {
                $id = $aufgegangenIn[$id];
            }

            return $id;
        };

        DB::beginTransaction();

        try {
            foreach ($this->findPairs() as $paar) {
                if (! isset($gewaehlt[$paar['old']->id]) && ! isset($gewaehlt[$paar['new']->id])) {
                    continue;
                }

                $ueberlebender = ConsolidatedStop::query()->findOrFail($wurzel($paar['old']->id));
                $juengerer = $paar['new']->fresh();

                $bericht[] = [
                    'survivor_id' => $ueberlebender->id,
                    'absorbed_id' => $juengerer->id,
                    'distance' => round($paar['distance'], 1),
                    'stop_times' => $this->merge($ueberlebender, $juengerer),
                ];
                $aufgegangenIn[$juengerer->id] = $ueberlebender->id;
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Renamed stop repair failed', ['exception' => $e->getMessage()]);

            throw $e;
        }

        Log::info('Renamed stops repaired', ['requested' => $stopIds, 'merged' => count($bericht), 'dry_run' => $dryRun]);

        return $bericht;
    }

    /**
     * Zieht `$juengerer` in `$ueberlebender` hinein und löscht ihn.
     *
     * @return int umgehängte Haltezeiten
     */
    private function merge(ConsolidatedStop $ueberlebender, ConsolidatedStop $juengerer): int
    {
        $alt = $ueberlebender->id;
        $neu = $juengerer->id;

        $haltezeiten = DB::table('consolidated_stop_times')->where('stop_id', $neu)->update(['stop_id' => $alt]);
        DB::table('consolidated_trips')->where('first_stop_id', $neu)->update(['first_stop_id' => $alt]);
        DB::table('consolidated_trips')->where('last_stop_id', $neu)->update(['last_stop_id' => $alt]);
        DB::table('trip_links')->where('stop_id', $neu)->update(['stop_id' => $alt]);

        $this->mergeVersions($ueberlebender, $juengerer);
        $this->mergeMembership($alt, $neu);

        $ueberlebender->update([
            'name_key' => $juengerer->name_key,
            'anchor_lat' => $juengerer->anchor_lat,
            'anchor_lon' => $juengerer->anchor_lon,
            'last_seen_at' => $juengerer->last_seen_at->greaterThan($ueberlebender->last_seen_at)
                ? $juengerer->last_seen_at
                : $ueberlebender->last_seen_at,
        ]);

        $juengerer->delete();

        Log::info('Renamed stop merged into its predecessor', [
            'survivor_id' => $alt,
            'absorbed_id' => $neu,
            'name_key' => $juengerer->name_key,
            'stop_times' => $haltezeiten,
        ]);

        return $haltezeiten;
    }

    /**
     * Die Namens-Historie wird eine: Die letzte alte Version endet am Tag vor der ersten
     * neuen, und an der Naht ist der Wechsel beobachtet — dieselbe Form, die der Import seit
     * der Umbenennungs-Regel selbst schreibt.
     */
    private function mergeVersions(ConsolidatedStop $ueberlebender, ConsolidatedStop $juengerer): void
    {
        $ersteNeue = $juengerer->versions()->orderBy('valid_from')->first();
        $letzteAlte = $ueberlebender->versions()->orderByDesc('valid_to')->first();

        if ($ersteNeue !== null && $letzteAlte !== null) {
            $ende = CarbonImmutable::parse($ersteNeue->valid_from->toDateString())->subDay();
            $beginn = CarbonImmutable::parse($letzteAlte->valid_from->toDateString());

            $letzteAlte->update([
                'valid_to' => ($ende->lessThan($beginn) ? $beginn : $ende)->toDateString(),
                'to_confirmed' => true,
            ]);
            $ersteNeue->update(['from_confirmed' => true]);
        }

        ConsolidatedStopVersion::query()
            ->where('consolidated_stop_id', $juengerer->id)
            ->update(['consolidated_stop_id' => $ueberlebender->id]);
    }

    /**
     * Die Haltestelle folgt dem aktuellen Namen: Der Überlebende wechselt in die Gruppe der
     * jüngeren Identität. Ausnahme ist eine von Hand gesetzte Zuordnung — sie bleibt, wie sie
     * ist. Leer zurückbleibende Gruppen ohne Betriebshof verschwinden.
     */
    private function mergeMembership(int $alt, int $neu): void
    {
        $altMitglied = StopGroupMember::query()->where('consolidated_stop_id', $alt)->first();
        $neuMitglied = StopGroupMember::query()->where('consolidated_stop_id', $neu)->first();

        if ($neuMitglied === null) {
            return;
        }

        $neueGruppe = (int) $neuMitglied->stop_group_id;

        if ($altMitglied !== null && $altMitglied->assigned_via === StopGroupOrigin::Manual) {
            $neuMitglied->delete();
            $this->stopGroups->dropIfOrphaned($neueGruppe);

            return;
        }

        $alteGruppe = $altMitglied === null ? null : (int) $altMitglied->stop_group_id;

        // Erst löschen, dann umhängen: `consolidated_stop_id` ist eindeutig.
        $altMitglied?->delete();
        $neuMitglied->update(['consolidated_stop_id' => $alt]);

        if ($alteGruppe !== null && $alteGruppe !== $neueGruppe) {
            $this->stopGroups->dropIfOrphaned($alteGruppe);
        }
    }

    /** Haversine-Distanz in Metern. */
    private function distance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dPhi = $phi2 - $phi1;
        $dLambda = deg2rad($lon2 - $lon1);

        $h = sin($dPhi / 2) ** 2 + cos($phi1) * cos($phi2) * sin($dLambda / 2) ** 2;

        return 2 * self::EARTH_RADIUS_METERS * asin(min(1.0, sqrt($h)));
    }
}
