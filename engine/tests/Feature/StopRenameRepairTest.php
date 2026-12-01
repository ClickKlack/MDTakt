<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\FahrplanTyp;
use App\Enums\StopGroupOrigin;
use App\Models\ConsolidatedStop;
use App\Models\ConsolidatedStopTime;
use App\Models\ConsolidatedStopVersion;
use App\Models\StopGroup;
use App\Models\StopGroupMember;
use App\Services\LineVersionDiffService;
use App\Services\StopGroupService;
use App\Services\StopRenameRepairService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConsolidatedFixtures;
use Tests\TestCase;

/**
 * Bereinigung der Halte, die vor der Umbenennungs-Regel doppelt angelegt wurden
 * (FAHRPLANPERIODEN §5.1, 01.12.2026).
 */
final class StopRenameRepairTest extends TestCase
{
    use RefreshDatabase;

    private ConsolidatedFixtures $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = new ConsolidatedFixtures;
    }

    /**
     * Legt einen Halt an genau diesem Punkt an, gesehen im angegebenen Zeitraum, mit einer
     * Namensversion über denselben Zeitraum.
     */
    private function haltAmPunkt(string $name, string $von, string $bis, string $lat = '52.1148100', string $lon = '11.6294130'): ConsolidatedStop
    {
        $halt = $this->f->halt($name);
        $halt->update([
            'anchor_lat' => $lat,
            'anchor_lon' => $lon,
            'first_seen_at' => $von.' 02:00:00',
            'last_seen_at' => $bis.' 02:00:00',
        ]);
        ConsolidatedStopVersion::query()->where('consolidated_stop_id', $halt->id)->update([
            'valid_from' => $von,
            'valid_to' => $bis,
            'from_confirmed' => false,
            'to_confirmed' => false,
        ]);

        return $halt->fresh();
    }

    public function test_repair_merges_a_renamed_stop_into_its_predecessor(): void
    {
        // Der reale Fall: Linie 2, Version 913 → 983.
        $alt = $this->haltAmPunkt('AMO/Steubenallee', '2026-09-21', '2026-10-20');
        $neu = $this->haltAmPunkt('AMO/Gruson-Gewächshäuser', '2026-10-25', '2026-11-29');

        $v1 = $this->f->version('2', FahrplanTyp::MoFrNormal, 1);
        $v2 = $this->f->version('2', FahrplanTyp::MoFrNormal, 2);
        $this->f->fahrt($v1, ['Start', 'AMO/Steubenallee', 'Ziel'], ['05:00:00', '05:06:00', '05:10:00']);
        $this->f->fahrt($v2, ['Start', 'AMO/Gruson-Gewächshäuser', 'Ziel'], ['05:00:00', '05:06:00', '05:10:00']);

        $bericht = app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), false);

        $this->assertSame([['survivor_id' => $alt->id, 'absorbed_id' => $neu->id, 'distance' => 0.0, 'stop_times' => 1]], $bericht);
        $this->assertNull(ConsolidatedStop::query()->find($neu->id));
        $this->assertSame(0, ConsolidatedStopTime::query()->where('stop_id', $neu->id)->count());

        $alt->refresh();
        $this->assertSame('amo/gruson-gewächshäuser', $alt->name_key);
        $this->assertSame('2026-11-29', $alt->last_seen_at->toDateString());

        $versionen = $alt->versions()->orderBy('valid_from')->get();
        $this->assertSame(['AMO/Steubenallee', 'AMO/Gruson-Gewächshäuser'], $versionen->pluck('name')->all());
        $this->assertSame('2026-10-24', $versionen[0]->valid_to->toDateString(), 'Alte Version endet am Tag vor der neuen');
        $this->assertTrue($versionen[0]->to_confirmed);
        $this->assertTrue($versionen[1]->from_confirmed);

        // Und genau dafür: Der Diff sieht keinen Laufweg-Wechsel mehr.
        $d = app(LineVersionDiffService::class)->diff($v1, $v2, false);
        $this->assertSame(1, $d['summary']['unchanged']);
        $this->assertSame(0, $d['summary']['changed']);
    }

    public function test_repair_moves_the_survivor_into_the_group_of_the_new_name(): void
    {
        $alt = $this->haltAmPunkt('AMO/Steubenallee', '2026-09-21', '2026-10-20');
        $this->haltAmPunkt('AMO/Gruson-Gewächshäuser', '2026-10-25', '2026-11-29');
        $alteGruppe = app(StopGroupService::class)->groupIdFor($alt->id);

        app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), false);

        $this->assertSame(
            'AMO/Gruson-Gewächshäuser',
            StopGroup::query()->whereKey(app(StopGroupService::class)->groupIdFor($alt->id))->value('name'),
        );
        $this->assertNull(StopGroup::query()->find($alteGruppe), 'Die leere alte Gruppe verschwindet');
    }

    public function test_repair_keeps_a_manual_group_assignment(): void
    {
        $alt = $this->haltAmPunkt('Halberst. Str./Leipz. Str.', '2026-09-21', '2026-10-25');
        $this->haltAmPunkt('Landgericht', '2026-11-01', '2026-11-29');
        $landgericht = StopGroup::query()->where('name', 'Landgericht')->sole();
        StopGroupMember::query()->where('consolidated_stop_id', $alt->id)
            ->update(['stop_group_id' => $landgericht->id, 'assigned_via' => StopGroupOrigin::Manual->value]);

        app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), false);

        $mitglied = StopGroupMember::query()->where('consolidated_stop_id', $alt->id)->sole();
        $this->assertSame($landgericht->id, (int) $mitglied->stop_group_id);
        $this->assertSame(StopGroupOrigin::Manual, $mitglied->assigned_via);
    }

    public function test_repair_does_not_drop_a_group_bound_to_a_depot(): void
    {
        $alt = $this->haltAmPunkt('IKEA SEV', '2026-09-21', '2026-11-22');
        $this->haltAmPunkt('IKEA', '2026-11-29', '2026-11-29');
        $alteGruppe = app(StopGroupService::class)->groupIdFor($alt->id);

        $hof = DB::table('depots')->insertGetId(['name' => 'Testhof', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('depot_stop_groups')->insert(['depot_id' => $hof, 'stop_group_id' => $alteGruppe]);

        app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), false);

        $this->assertNotNull(StopGroup::query()->find($alteGruppe), 'Hof-Pflege darf nicht mitgerissen werden');
    }

    public function test_repair_leaves_stops_seen_at_the_same_time_apart(): void
    {
        // Bördepark Ost: Tram- und Bus-Halt auf demselben Punkt, beide im Feed.
        $this->haltAmPunkt('Bördepark Ost', '2026-09-21', '2026-11-29');
        $this->haltAmPunkt('Bördepark Ost, alle Richtungen', '2026-09-21', '2026-11-29');

        $this->assertSame([], app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), false));
        $this->assertSame(2, ConsolidatedStop::query()->count());
    }

    public function test_repair_ignores_different_points(): void
    {
        $this->haltAmPunkt('Alpha', '2026-09-21', '2026-10-20');
        // 22 m nördlich — jenseits der Steig-Schwelle.
        $this->haltAmPunkt('Gamma', '2026-10-25', '2026-11-29', '52.1150100');

        $this->assertSame([], app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), false));
    }

    public function test_repair_finds_platforms_whose_anchor_moved_a_few_meters(): void
    {
        // Der reale Fall Landgericht: Der neue Name bekam an einem Nachbar-Steig eine eigene
        // Identität, ihr Anker liegt 5 m neben dem des alten Steigs.
        $alt = $this->haltAmPunkt('Halberst. Str./Leipz. Str.', '2026-09-21', '2026-10-25', '52.1177560', '11.6186200');
        $neu = $this->haltAmPunkt('Landgericht', '2026-11-01', '2026-11-29', '52.1178000', '11.6187070');

        $bericht = app(StopRenameRepairService::class)->repair([$alt->id], false);

        $this->assertSame($neu->id, $bericht[0]['absorbed_id']);
        $this->assertEqualsWithDelta(7.4, $bericht[0]['distance'], 0.5);

        $alt->refresh();
        $this->assertSame('52.1178000', sprintf('%.7F', (float) $alt->anchor_lat), 'Der Anker folgt dem aktuellen Feed');
        $this->assertSame('11.6187070', sprintf('%.7F', (float) $alt->anchor_lon));
    }

    public function test_repair_follows_a_chain_of_renames(): void
    {
        $a = $this->haltAmPunkt('Alpha', '2026-09-01', '2026-09-20');
        $b = $this->haltAmPunkt('Beta', '2026-09-27', '2026-10-20');
        $c = $this->haltAmPunkt('Gamma', '2026-10-25', '2026-11-29');

        $bericht = app(StopRenameRepairService::class)->repair([$a->id, $b->id, $c->id], false);

        $this->assertSame([[$a->id, $b->id], [$a->id, $c->id]], array_map(
            static fn (array $z): array => [$z['survivor_id'], $z['absorbed_id']],
            $bericht,
        ));
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $a->versions()->orderBy('valid_from')->pluck('name')->all());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->haltAmPunkt('AMO/Steubenallee', '2026-09-21', '2026-10-20');
        $this->haltAmPunkt('AMO/Gruson-Gewächshäuser', '2026-10-25', '2026-11-29');

        $bericht = app(StopRenameRepairService::class)->repair(ConsolidatedStop::query()->pluck('id')->all(), true);

        $this->assertCount(1, $bericht);
        $this->assertSame(2, ConsolidatedStop::query()->count());
    }

    public function test_repair_merges_only_the_chosen_pairs(): void
    {
        $amo = $this->haltAmPunkt('AMO/Steubenallee', '2026-09-21', '2026-10-20');
        $this->haltAmPunkt('AMO/Gruson-Gewächshäuser', '2026-10-25', '2026-11-29');
        $ikea = $this->haltAmPunkt('IKEA SEV', '2026-09-21', '2026-11-22', '52.1000000', '11.6000000');
        $ikeaNeu = $this->haltAmPunkt('IKEA', '2026-11-29', '2026-11-29', '52.1000000', '11.6000000');

        $bericht = app(StopRenameRepairService::class)->repair([$amo->id], false);

        $this->assertSame([$amo->id], array_column($bericht, 'survivor_id'));
        $this->assertNotNull(ConsolidatedStop::query()->find($ikea->id), 'Nicht genannt — bleibt');
        $this->assertNotNull(ConsolidatedStop::query()->find($ikeaNeu->id), 'Nicht genannt — bleibt');
    }

    public function test_command_without_stop_only_lists_candidates(): void
    {
        $this->haltAmPunkt('AMO/Steubenallee', '2026-09-21', '2026-10-20');
        $this->haltAmPunkt('AMO/Gruson-Gewächshäuser', '2026-10-25', '2026-11-29');

        $this->artisan('stops:merge-renamed')
            ->expectsOutputToContain('Nur Kandidaten')
            ->assertSuccessful();

        $this->assertSame(2, ConsolidatedStop::query()->count());
    }

    public function test_command_merges_the_named_pair_and_is_idempotent(): void
    {
        $this->haltAmPunkt('AMO/Steubenallee', '2026-09-21', '2026-10-20');
        $neu = $this->haltAmPunkt('AMO/Gruson-Gewächshäuser', '2026-10-25', '2026-11-29');

        $this->artisan('stops:merge-renamed', ['--stop' => [$neu->id], '--dry-run' => true])
            ->expectsOutputToContain('Probelauf')
            ->assertSuccessful();
        $this->artisan('stops:merge-renamed', ['--stop' => [$neu->id]])
            ->expectsOutputToContain('1 Halte zusammengeführt')
            ->assertSuccessful();
        $this->artisan('stops:merge-renamed', ['--stop' => [$neu->id]])
            ->expectsOutputToContain('Nichts zu tun')
            ->assertSuccessful();
    }
}
