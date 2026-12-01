<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ConsolidatedStop;
use App\Services\ConsolidatedStopNameResolver;
use App\Services\StopRenameRepairService;
use Illuminate\Console\Command;

/**
 * Führt Halte zusammen, die vor der Umbenennungs-Regel doppelt angelegt wurden
 * (FAHRPLANPERIODEN §5.1, 01.12.2026; DEPLOYMENT §7b-ter).
 *
 * Ohne `--stop` nur eine Kandidatenliste — zusammengeführt wird ausschließlich, was ausdrücklich
 * genannt ist. Nicht jede Namensfolge auf demselben Punkt ist zweifelsfrei eine Umbenennung.
 */
final class MergeRenamedStopsCommand extends Command
{
    protected $signature = 'stops:merge-renamed
                            {--stop=* : Halt-Id (alt oder neu) des Paars, das zusammengeführt werden soll; mehrfach angebbar}
                            {--dry-run : Nur berichten, nichts schreiben}';

    protected $description = 'Umbenannte Halte, die als neue Identität angelegt wurden, mit ihrem Vorgänger zusammenführen';

    public function handle(StopRenameRepairService $repair, ConsolidatedStopNameResolver $names): int
    {
        $ketten = $repair->findChains();

        if ($ketten === []) {
            $this->info('Nichts zu tun — keine doppelt angelegten Halte gefunden.');

            return self::SUCCESS;
        }

        // Namen vor dem Lauf auflösen — danach gibt es die jüngere Identität nicht mehr.
        $ids = [];
        foreach ($ketten as $kette) {
            foreach ($kette as $halt) {
                $ids[] = $halt->id;
            }
        }
        $namen = $names->namesFor($ids);

        $gewaehlt = array_map(intval(...), (array) $this->option('stop'));

        if ($gewaehlt === []) {
            $this->table(
                ['Bleibt', 'Alter Name', 'Geht auf', 'Neuer Name'],
                $this->candidateRows($ketten, $namen),
            );
            $this->warn('Nur Kandidaten — zusammengeführt wird mit --stop=<Id> je Paar.');

            return self::SUCCESS;
        }

        $bericht = $repair->repair($gewaehlt, (bool) $this->option('dry-run'));

        if ($bericht === []) {
            $this->warn('Keine der genannten Halt-Ids gehört zu einem Kandidatenpaar.');

            return self::FAILURE;
        }

        $this->table(
            ['Bleibt', 'Alter Name', 'Geht auf', 'Neuer Name', 'Haltezeiten'],
            array_map(static fn (array $z): array => [
                $z['survivor_id'],
                $namen[$z['survivor_id']] ?? '—',
                $z['absorbed_id'],
                $namen[$z['absorbed_id']] ?? '—',
                $z['stop_times'],
            ], $bericht),
        );

        if ($this->option('dry-run')) {
            $this->warn('Probelauf — es wurde nichts geschrieben.');

            return self::SUCCESS;
        }

        $this->info(count($bericht).' Halte zusammengeführt.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array<int, ConsolidatedStop>>  $ketten
     * @param  array<int, string>  $namen
     * @return array<int, array<int, int|string>>
     */
    private function candidateRows(array $ketten, array $namen): array
    {
        $zeilen = [];

        foreach ($ketten as $kette) {
            $erster = array_shift($kette);

            foreach ($kette as $halt) {
                $zeilen[] = [$erster->id, $namen[$erster->id] ?? '—', $halt->id, $namen[$halt->id] ?? '—'];
            }
        }

        return $zeilen;
    }
}
