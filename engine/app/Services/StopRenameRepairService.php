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
 * doppelt angelegt wurden: alter und neuer Name auf demselben Punkt, zwei Identitäten.
 *
 * **Erkennung:** gleicher Anker, verschiedener Namensschlüssel, und die Identitäten wurden
 * **nacheinander** gesehen — die jüngere zum ersten Mal erst, nachdem die ältere zum letzten
 * Mal da war. Liegen auf einem Punkt Identitäten, die gleichzeitig im Feed standen
 * („Bördepark Ost" neben „Bördepark Ost, alle Richtungen"), bleibt der ganze Punkt unberührt.
 *
 * **Zusammenführung:** Die älteste Identität überlebt — an ihr hängt die längere Geschichte.
 * Sie übernimmt Haltezeiten, Fahrt-Enden, Verknüpfungen, die Namens-Historie und den
 * aktuellen Namensschlüssel der jüngeren; die jüngere wird gelöscht. Die Signatur einer Fahrt
 * enthält keine Halte, Versionen und Fingerprints bleiben deshalb unberührt.
 */
final class StopRenameRepairService
{
    public function __construct(private readonly StopGroupService $stopGroups) {}

    /**
     * Die Ketten je Punkt, älteste Identität zuerst.
     *
     * @return array<int, array<int, ConsolidatedStop>>
     */
    public function findChains(): array
    {
        $punkte = DB::table('consolidated_stops')
            ->select('anchor_lat', 'anchor_lon')
            ->groupBy('anchor_lat', 'anchor_lon')
            ->havingRaw('count(distinct name_key) > 1')
            ->get();

        $ketten = [];

        foreach ($punkte as $punkt) {
            $halte = ConsolidatedStop::query()
                ->where('anchor_lat', $punkt->anchor_lat)
                ->where('anchor_lon', $punkt->anchor_lon)
                ->orderBy('first_seen_at')
                ->orderBy('id')
                ->get()
                ->values();

            if ($this->isSequential($halte->all())) {
                $ketten[] = $halte->all();

                continue;
            }

            Log::debug('Stops on identical point seen concurrently, left apart', [
                'consolidated_stop_ids' => $halte->pluck('id')->all(),
            ]);
        }

        return $ketten;
    }

    /**
     * Führt die Ketten zusammen, die einen der genannten Halte enthalten — alter oder neuer
     * Identität, beides trifft dieselbe Kette. Bewusst keine Vorgabe „alle": Nicht jede
     * Namensfolge auf demselben Punkt ist zweifelsfrei eine Umbenennung (`IKEA SEV` → `IKEA`),
     * das entscheidet ein Mensch je Paar.
     *
     * Mit `$dryRun` läuft alles in einer Transaktion, die am Ende verworfen wird — der Bericht
     * zeigt dann, was ein echter Lauf täte.
     *
     * @param  array<int, int>  $stopIds
     * @return array<int, array{survivor_id: int, absorbed_id: int, stop_times: int}>
     */
    public function repair(array $stopIds, bool $dryRun): array
    {
        $bericht = [];
        $gewaehlt = array_flip($stopIds);

        DB::beginTransaction();

        try {
            foreach ($this->findChains() as $kette) {
                $getroffen = array_filter($kette, static fn (ConsolidatedStop $h): bool => isset($gewaehlt[$h->id]));

                if ($getroffen === []) {
                    continue;
                }

                $ueberlebender = array_shift($kette);

                foreach ($kette as $juengerer) {
                    $bericht[] = [
                        'survivor_id' => $ueberlebender->id,
                        'absorbed_id' => $juengerer->id,
                        'stop_times' => $this->merge($ueberlebender, $juengerer),
                    ];
                }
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

    /**
     * Wahr, wenn jede Identität erst auftaucht, nachdem alle früheren verschwunden sind.
     *
     * @param  array<int, ConsolidatedStop>  $halte
     */
    private function isSequential(array $halte): bool
    {
        $zuletzt = null;

        foreach ($halte as $halt) {
            if ($zuletzt !== null && ! $halt->first_seen_at->greaterThan($zuletzt)) {
                return false;
            }

            $zuletzt = $zuletzt === null || $halt->last_seen_at->greaterThan($zuletzt) ? $halt->last_seen_at : $zuletzt;
        }

        return true;
    }
}
