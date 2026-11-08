<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\FahrplanTyp;
use App\Models\ConsolidatedTrip;
use App\Models\SchedulePeriod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConsolidatedFixtures;
use Tests\TestCase;

/**
 * Netzweite Versionsstände: erst der Stand, dann die Haltestelle (KURSE §2 K7, entschieden
 * 08.11.2026).
 */
final class NetworkStandTest extends TestCase
{
    use RefreshDatabase;

    private ConsolidatedFixtures $f;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->f = new ConsolidatedFixtures;
        $this->token = User::factory()->create()->createToken('test')->plainTextToken;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function hole(SchedulePeriod $periode, ?string $mode = null, FahrplanTyp $typ = FahrplanTyp::MoFrNormal): array
    {
        $query = http_build_query(array_filter([
            'period' => $periode->id,
            'day_type' => $typ->value,
            'mode' => $mode,
        ], static fn ($v): bool => $v !== null));

        return $this->withToken($this->token)
            ->getJson("/api/v1/admin/stop-links/stands?{$query}")
            ->assertOk()
            ->json('data');
    }

    /**
     * Die offene Zahl einer Haltestelle in einem Stand; `null`, wenn sie dort nicht vorkommt.
     *
     * @param  array<string, mixed>  $stand
     */
    private function offenAn(array $stand, string $name): ?int
    {
        $id = $this->f->haltestelle($name)->id;

        foreach ($stand['stop_groups'] as $gruppe) {
            if ($gruppe['id'] === $id) {
                return $gruppe['open']['total'];
            }
        }

        return null;
    }

    private function verknuepfe(?ConsolidatedTrip $von, ?ConsolidatedTrip $nach): void
    {
        $this->withToken($this->token)->postJson('/api/v1/admin/trip-links', array_filter([
            'kind' => $von !== null && $nach !== null ? 'link' : ($von !== null ? 'end' : 'start'),
            'from_trip_id' => $von?->id,
            'to_trip_id' => $nach?->id,
        ]))->assertCreated();
    }

    /**
     * Linie 2 gilt durchgehend, Linie 13 wechselt in der Mitte die Version — beide an
     * Sudenburg. Das ist der Aufbau, an dem sich Stände überhaupt unterscheiden.
     *
     * @return array{0: ConsolidatedTrip, 1: ConsolidatedTrip, 2: ConsolidatedTrip}
     */
    private function versionswechselAnSudenburg(SchedulePeriod $periode): array
    {
        $zwei = $this->f->version('2', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($zwei, '2026-08-17', '2026-08-28');

        $alt = $this->f->version('13', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($alt, '2026-08-17', '2026-08-21');

        $neu = $this->f->version('13', FahrplanTyp::MoFrNormal, 2, $periode);
        $this->f->gueltigkeit($neu, '2026-08-24', '2026-08-28');

        return [
            $this->f->fahrt($zwei, ['Kannenstieg', 'Sudenburg'], ['06:00:00', '06:42:00']),
            $this->f->fahrt($alt, ['Sudenburg', 'Herrenkrug'], ['06:44:00', '07:20:00']),
            $this->f->fahrt($neu, ['Sudenburg', 'Herrenkrug'], ['06:44:00', '07:20:00'], 'sig-13-neu'),
        ];
    }

    public function test_requires_authentication(): void
    {
        $periode = $this->f->periode();

        $this->getJson("/api/v1/admin/stop-links/stands?period={$periode->id}&day_type=mo_fr")
            ->assertStatus(401)
            ->assertJsonPath('error.code', 401);
    }

    public function test_missing_period_is_rejected(): void
    {
        $this->withToken($this->token)
            ->getJson('/api/v1/admin/stop-links/stands?day_type=mo_fr')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 422);
    }

    public function test_unknown_mode_is_rejected(): void
    {
        $periode = $this->f->periode();

        $this->withToken($this->token)
            ->getJson("/api/v1/admin/stop-links/stands?period={$periode->id}&day_type=mo_fr&mode=faehre")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 422);
    }

    public function test_a_period_without_trips_yields_no_stands(): void
    {
        $this->assertSame([], $this->hole($this->f->periode()));
    }

    /**
     * Der Wechsel der 13 zerschneidet den Zeitraum — für das ganze Netz, auch für Haltestellen,
     * an denen die 13 gar nicht hält.
     */
    public function test_stands_are_folded_across_all_stops(): void
    {
        $periode = $this->f->periode();
        $this->versionswechselAnSudenburg($periode);

        // Eine Linie weit weg, die nur die Periode über gilt.
        $sechs = $this->f->version('6', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($sechs, '2026-08-17', '2026-08-28');
        $this->f->fahrt($sechs, ['Diesdorf', 'Herrenkrug'], ['08:00:00', '08:40:00']);

        $staende = $this->hole($periode);

        $this->assertCount(2, $staende);
        $this->assertSame(['2026-08-17', '2026-08-21'], [$staende[0]['valid_from'], $staende[0]['valid_to']]);
        $this->assertSame(['2026-08-24', '2026-08-28'], [$staende[1]['valid_from'], $staende[1]['valid_to']]);
        $this->assertSame([0, 1], array_column($staende, 'index'));

        // Diesdorf liegt in beiden Ständen, obwohl dort nichts wechselt.
        $this->assertSame(1, $this->offenAn($staende[0], 'Diesdorf'));
        $this->assertSame(1, $this->offenAn($staende[1], 'Diesdorf'));
    }

    public function test_each_stand_reports_open_counts_per_stop_group(): void
    {
        $periode = $this->f->periode();
        $this->versionswechselAnSudenburg($periode);

        $staende = $this->hole($periode);

        foreach ($staende as $stand) {
            // Je Stand: die 2 endet an Sudenburg, eine 13 beginnt dort, und an den anderen
            // Enden je eine Seite.
            $this->assertSame(2, $this->offenAn($stand, 'Sudenburg'));
            $this->assertSame(1, $this->offenAn($stand, 'Kannenstieg'));
            $this->assertSame(1, $this->offenAn($stand, 'Herrenkrug'));
            $this->assertSame(4, $stand['open']['total']);
            $this->assertSame(4, $stand['open']['tram']);
            $this->assertSame(
                $stand['open']['total'],
                array_sum(array_map(static fn (array $g): int => $g['open']['total'], $stand['stop_groups'])),
            );
        }
    }

    public function test_a_decided_trip_no_longer_counts_as_open_in_the_stand(): void
    {
        $periode = $this->f->periode();
        [$ankunft] = $this->versionswechselAnSudenburg($periode);

        // Einrücken: bewusst offen gelassen, also entschieden.
        $this->verknuepfe($ankunft, null);

        foreach ($this->hole($periode) as $stand) {
            $this->assertSame(1, $this->offenAn($stand, 'Sudenburg'), 'Nur noch die 13 ist offen.');
        }
    }

    /**
     * Ein Anschluss, der nur im ersten Stand gilt, schließt die Fahrt im zweiten nicht — dort
     * braucht sie einen eigenen. Sonst sähe der zweite Stand fertig aus, obwohl die Ankunft
     * nach dem Wechseltag keinen Nachfolger hat.
     */
    public function test_a_link_of_another_stand_does_not_close_the_trip(): void
    {
        $periode = $this->f->periode();
        [$ankunft, $alteAbfahrt] = $this->versionswechselAnSudenburg($periode);

        $this->verknuepfe($ankunft, $alteAbfahrt);

        $staende = $this->hole($periode);

        $this->assertSame(0, $this->offenAn($staende[0], 'Sudenburg'));
        $this->assertSame(2, $this->offenAn($staende[1], 'Sudenburg'));
    }

    /**
     * Eine fertige Haltestelle bleibt in der Liste — „fertig" ist etwas anderes als „kommt hier
     * nicht vor".
     */
    public function test_a_finished_stop_group_stays_in_the_list_with_zero(): void
    {
        $periode = $this->f->periode();
        $version = $this->f->version('1', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($version, '2026-08-17', '2026-08-28');
        $fahrt = $this->f->fahrt($version, ['Kannenstieg', 'Sudenburg'], ['06:00:00', '06:30:00']);

        $this->verknuepfe($fahrt, null);

        $staende = $this->hole($periode);

        $this->assertSame(0, $this->offenAn($staende[0], 'Sudenburg'));
        $this->assertSame(1, $this->offenAn($staende[0], 'Kannenstieg'));
    }

    /**
     * Die Pflege läuft in Stufen, erst die Straßenbahn. Ein Versionswechsel einer Buslinie
     * darf den Tram-Stand nicht zerschneiden.
     */
    public function test_mode_filter_folds_only_versions_of_that_mode(): void
    {
        $periode = $this->f->periode();

        $tram = $this->f->version('1', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($tram, '2026-08-17', '2026-08-28');
        $this->f->fahrt($tram, ['Kannenstieg', 'Sudenburg'], ['06:00:00', '06:30:00']);

        $busAlt = $this->f->version('52', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($busAlt, '2026-08-17', '2026-08-21');
        $busNeu = $this->f->version('52', FahrplanTyp::MoFrNormal, 2, $periode);
        $this->f->gueltigkeit($busNeu, '2026-08-24', '2026-08-28');

        foreach ([$busAlt, $busNeu] as $i => $version) {
            $this->f->fahrt($version, ['Sudenburg', 'Reform'], ['07:00:00', '07:20:00'], 'sig-52-'.$i)
                ->update(['route_type' => 3]);
        }

        $tramStaende = $this->hole($periode, 'tram');
        $this->assertCount(1, $tramStaende);
        $this->assertSame(2, $tramStaende[0]['open']['total']);
        $this->assertArrayNotHasKey('bus', $tramStaende[0]['open']);
        $this->assertNull($this->offenAn($tramStaende[0], 'Reform'));

        $busStaende = $this->hole($periode, 'bus');
        $this->assertCount(2, $busStaende);
        $this->assertSame(2, $busStaende[0]['open']['bus']);
        $this->assertArrayNotHasKey('tram', $busStaende[0]['open']);

        // Ohne Verkehrsmittel zerschneidet der Bus auch die Tram.
        $this->assertCount(2, $this->hole($periode));
    }

    public function test_a_trip_ending_and_starting_at_the_stop_counts_twice(): void
    {
        $periode = $this->f->periode();
        $version = $this->f->version('10', FahrplanTyp::MoFrNormal, 1, $periode);
        $this->f->gueltigkeit($version, '2026-08-17', '2026-08-28');
        $this->f->fahrt($version, ['Sudenburg', 'Lemsdorf', 'Sudenburg'], ['06:00:00', '06:10:00', '06:20:00']);

        $staende = $this->hole($periode);

        $this->assertSame(2, $this->offenAn($staende[0], 'Sudenburg'));
        $this->assertNull($this->offenAn($staende[0], 'Lemsdorf'));
    }

    public function test_other_day_types_are_not_mixed_in(): void
    {
        $periode = $this->f->periode();
        $sonntag = $this->f->version('1', FahrplanTyp::SoFeiertag, 1, $periode);
        $this->f->gueltigkeit($sonntag, '2026-08-17', '2026-08-28');
        $this->f->fahrt($sonntag, ['Kannenstieg', 'Sudenburg'], ['08:00:00', '08:30:00']);

        $this->assertSame([], $this->hole($periode));
        $this->assertCount(1, $this->hole($periode, typ: FahrplanTyp::SoFeiertag));
    }

    /**
     * Die Zahl an der Haltestelle muss die des Boards sein, das der Editor beim Klick öffnet
     * (`on` = erster Tag des Stands). Sonst zeigt der Chip „2 offen" und das Board „fertig".
     */
    public function test_stop_group_count_matches_the_board_on_the_first_day(): void
    {
        $periode = $this->f->periode();
        [$ankunft, $alteAbfahrt] = $this->versionswechselAnSudenburg($periode);
        $this->verknuepfe($ankunft, $alteAbfahrt);

        $gruppe = $this->f->haltestelle('Sudenburg')->id;

        foreach ($this->hole($periode) as $stand) {
            $board = $this->withToken($this->token)
                ->getJson("/api/v1/admin/stop-links?stop_group={$gruppe}&period={$periode->id}&day_type=mo_fr&on={$stand['valid_from']}")
                ->assertOk()
                ->json('data');

            $this->assertSame($this->offenAn($stand, 'Sudenburg'), $board['open_count'], 'Stand '.$stand['index']);
        }
    }
}
