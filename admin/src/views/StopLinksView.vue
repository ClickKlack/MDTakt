<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import AppHeader from '../components/AppHeader.vue'
import AutoLinkPanel from '../components/AutoLinkPanel.vue'
import StopLinkBoard from '../components/StopLinkBoard.vue'
import { FAHRPLAN_TYPEN, fetchLines, type FahrplanTyp, type Line } from '../services/lines'
import { fetchSchedulePeriods, periodOptionLabel, type SchedulePeriod } from '../services/schedulePeriods'
import { assignCourse, detachCourse } from '../services/courses'
import { fetchDepots, setTripLinkDepot, type Depot } from '../services/depots'
import { fetchStopGroups, type StopGroup } from '../services/stopGroups'
import {
  createTripLink,
  deleteTripLink,
  fetchNetworkStands,
  fetchStopLinkBoard,
  setTripLinkThroughRun,
  type AutoLinkParams,
  type AutoLinkResult,
  type NetworkStand,
  type StopLinkBoard as Board,
  type TripLinkWarning,
} from '../services/stopLinks'
import { formatDate, todayDate } from '../utils/timezone'

const route = useRoute()
const router = useRouter()

const haltestellen = ref<StopGroup[]>([])
const perioden = ref<SchedulePeriod[]>([])
const linienVerzeichnis = ref<Record<string, Line>>({})

const suche = ref('')
const gewaehlteHaltestelle = ref<number | null>(null)
const gewaehltePeriode = ref<number | null>(null)
const dayType = ref<FahrplanTyp>('mo_fr')
/**
 * Die netzweiten Versionsstände — die Auswahl **vor** der Haltestelle (KURSE §2 K7, 08.11.2026).
 * Gepflegt wird Stand für Stand; erst so ist ablesbar, wann einer fertig ist.
 */
const staende = ref<NetworkStand[]>([])
/** Index eines netzweiten Stands, nicht des Stands an der Haltestelle. */
const gewaehlterStand = ref<number | null>(null)
const stand = computed(() => staende.value.find((st) => st.index === gewaehlterStand.value) ?? null)
const modeFilter = ref<'tram' | 'bus' | null>(null)
/**
 * Leer = alle Linien. Bewusst eine Mehrfachauswahl: Ein Linienwechsel 1 → 13 ist manchmal
 * Absicht und manchmal nicht, und nur wer pflegt, weiss welcher Fall vorliegt. Mit genau einer
 * waehlbaren Linie liesse sich der gewollte Wechsel nur ueber „Alle" automatisieren — und damit
 * liefen alle uebrigen Linien der Haltestelle mit.
 */
const lineFilter = ref<string[]>([])
/**
 * Eigene Auswahl fuer die Abfahrten (rechte Spalte). `null` = folgt der Ankunft — dann verhaelt
 * sich alles wie mit einer gemeinsamen Auswahl. Ueber den Tag wechselt die Systematik: morgens
 * wird die 1 zur 13, mittags bleibt sie die 1. Mit nur einer Auswahl fuer beide Seiten liefe
 * 1 → 1 immer mit, wo 1 → 13 gemeint ist.
 */
const startingLineFilter = ref<string[] | null>(null)
/** Die wirksame Auswahl der rechten Spalte. */
const abfahrtFilter = computed(() => startingLineFilter.value ?? lineFilter.value)

/**
 * Entschiedenes ausblenden: Es bleiben nur Zeilen, an denen noch etwas offen ist. Reine
 * Anzeige — der Mengen-Lauf faesst Entschiedenes ohnehin nicht an.
 */
const nurUnentschiedene = ref(false)

const board = ref<Board | null>(null)
const auswahl = ref<number | null>(null)
/**
 * Nur die aktiven Hoefe: Ein stillgelegter bleibt an bestehenden Entscheidungen lesbar, nimmt
 * aber nichts Neues mehr auf — er gehoert deshalb nicht in die Auswahl.
 */
const betriebshoefe = ref<Depot[]>([])

const loading = ref(true)
const loadingBoard = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)
const hinweise = ref<TripLinkWarning[]>([])
/** Positive Rueckmeldung — getrennt von den Warnungen, damit beides sein Gewicht behaelt. */
const erfolg = ref<string | null>(null)

/** Nur Haltestellen mit offenen Anschluessen zeigen — die reine Abarbeitungsliste. */
const nurOffene = ref(false)

/** Die offenen Zahlen je Haltestelle im gewaehlten Stand — wer fehlt, kommt dort nicht vor. */
const offenImStand = computed(
  () => new Map((stand.value?.stop_groups ?? []).map((g) => [g.id, offeneImStand(g)])),
)

/** Offene Fahrten dieser Haltestelle im **gewaehlten Stand** und Verkehrsmittel. */
function offeneAn(halt: StopGroup): number {
  return offenImStand.value.get(halt.id) ?? 0
}

const gefiltert = computed(() => {
  const begriff = suche.value.trim().toLowerCase()

  const liste = haltestellen.value.filter((h) => {
    // Nur, was im gewaehlten Stand ueberhaupt vorkommt — eine Endstelle, an der hier nichts
    // beginnt oder endet, hat in diesem Stand nichts zu pflegen.
    if (!offenImStand.value.has(h.id)) {
      return false
    }
    // Das Verkehrsmittel entscheidet mit, welche Haltestellen ueberhaupt in Frage kommen:
    // Wer die Strassenbahn abarbeitet, hat an einer reinen Buslinie nichts zu tun.
    if (modeFilter.value !== null && !h.modes.includes(modeFilter.value)) {
      return false
    }
    if (nurOffene.value && offeneAn(h) === 0) {
      return false
    }
    return begriff === '' || h.name.toLowerCase().includes(begriff)
  })

  return liste.slice(0, 40)
})

/** Wie viele Haltestellen der Filter verschweigt — sonst waere die Liste still unvollstaendig. */
const verborgen = computed(() => {
  const begriff = suche.value.trim().toLowerCase()
  const imFilter = haltestellen.value.filter(
    (h) => offenImStand.value.has(h.id) && (begriff === '' || h.name.toLowerCase().includes(begriff)),
  )
  return imFilter.length - gefiltert.value.length
})

/** Offene Fahrten eines Stands (oder einer Haltestelle darin) im gewaehlten Verkehrsmittel. */
function offeneImStand(eintrag: { open: { total: number } & Partial<Record<'tram' | 'bus', number>> }): number {
  return modeFilter.value === null ? eintrag.open.total : (eintrag.open[modeFilter.value] ?? 0)
}

/** Die gewaehlte Haltestelle kommt im gewaehlten Stand gar nicht vor. */
const haltestelleNichtImStand = computed(
  () => gewaehlteHaltestelle.value !== null && stand.value !== null && !offenImStand.value.has(gewaehlteHaltestelle.value),
)

/**
 * Die offenen Fahrten dieser Haltestelle im gewaehlten Verkehrsmittel — aus dem Board gerechnet.
 * Sie stimmt mit der Zahl am Chip ueberein: Beide zaehlen im gewaehlten Stand.
 *
 * Bewusst ohne den Linienfilter: Die Stufe, die hier zaehlt, ist das Verkehrsmittel. Wer
 * einzelne Linien ausblendet, will den Ausschnitt sehen, nicht den Pflegestand verkleinern.
 */
const offeneImMittel = computed(() => {
  if (board.value === null) {
    return 0
  }

  return [...board.value.ending, ...board.value.starting].filter(
    (f) => f.decision === null && (modeFilter.value === null || f.mode === modeFilter.value),
  ).length
})

/** Haltestellen, an denen nur endet oder nur beginnt — dort fehlt meist ein Bahnsteig. */
const einseitige = computed(() => haltestellen.value.filter((h) => h.one_sided).length)

/** Die Linien, die an diesem Halt tatsächlich beginnen oder enden — nur die sind filterbar. */
const linienAmHalt = computed(() => {
  if (board.value === null) {
    return []
  }

  const alle = [...board.value.ending, ...board.value.starting]
    .filter((f) => modeFilter.value === null || f.mode === modeFilter.value)
    .map((f) => f.line)

  return [...new Set(alle)].sort((a, b) => a.localeCompare(b, 'de', { numeric: true }))
})


onMounted(async () => {
  try {
    // Nur Endstellen: An einem reinen Durchfahrts-Halt kann die Umlauf-Pflege nichts tun,
    // und netzweit sind das rund 250 von 315 Haltestellen.
    const [p, l, b] = await Promise.all([fetchSchedulePeriods(), fetchLines(), fetchDepots(true)])
    perioden.value = p
    linienVerzeichnis.value = Object.fromEntries(l.map((linie) => [linie.route_short_name, linie]))
    betriebshoefe.value = b

    // Auswahl aus der URL übernehmen, damit eine Haltestelle verlinkbar bleibt.
    gewaehlteHaltestelle.value = Number(route.query.stop_group) || null
    gewaehltePeriode.value =
      Number(route.query.period) || p.find((periode) => periode.status === 'current')?.id || p[0]?.id || null
    dayType.value = ((route.query.day_type as FahrplanTyp) ?? 'mo_fr') as FahrplanTyp
    gewaehlterStand.value = route.query.stand === undefined ? null : Number(route.query.stand)

    // Erst jetzt: Haltestellen und Stände hängen an Periode und Fahrplantyp.
    await Promise.all([ladeHaltestellen(), ladeStaende()])

    if (gewaehlteHaltestelle.value !== null) {
      await ladeBoard()
    }
  } catch {
    error.value = 'Haltestellen, Perioden oder Linien konnten nicht geladen werden.'
  } finally {
    loading.value = false
  }
})

/**
 * Das Haltestellen-Verzeichnis samt Arbeitslast.
 *
 * Nur Endstellen: An einem reinen Durchfahrts-Halt kann die Umlauf-Pflege nichts tun, und
 * netzweit sind das rund 250 von 315 Haltestellen.
 */
async function ladeHaltestellen(): Promise<void> {
  haltestellen.value = await fetchStopGroups(null, true, gewaehltePeriode.value, dayType.value)
}

/**
 * Die netzweiten Stände samt offener Zahlen. Ein gewählter Stand bleibt, solange es ihn gibt;
 * sonst wird vorausgewählt: der Stand, der heute enthält — sonst der erste noch offene, sonst
 * der letzte.
 */
async function ladeStaende(): Promise<void> {
  if (gewaehltePeriode.value === null) {
    staende.value = []
    gewaehlterStand.value = null
    return
  }

  staende.value = await fetchNetworkStands(gewaehltePeriode.value, dayType.value, modeFilter.value)

  if (staende.value.some((st) => st.index === gewaehlterStand.value)) {
    return
  }

  const heute = todayDate()
  const vorauswahl =
    staende.value.find((st) => st.ranges.some((r) => r.valid_from <= heute && heute <= r.valid_to)) ??
    staende.value.find((st) => offeneImStand(st) > 0) ??
    staende.value[staende.value.length - 1]

  gewaehlterStand.value = vorauswahl?.index ?? null
}

/**
 * Nach einer Entscheidung: Board und Stände zugleich, damit Chip- und Stand-Zahl mitlaufen.
 * Eine Kursnummer ändert an den Zahlen nichts — dort genügt das Board.
 */
async function ladeNachEntscheidung(): Promise<void> {
  await Promise.all([ladeBoard(), ladeStaende()])
}

async function ladeBoard(): Promise<void> {
  if (
    gewaehlteHaltestelle.value === null ||
    gewaehltePeriode.value === null ||
    stand.value === null ||
    haltestelleNichtImStand.value
  ) {
    board.value = null
    spiegelUrl()
    return
  }

  loadingBoard.value = true
  error.value = null

  try {
    board.value = await fetchStopLinkBoard(
      gewaehlteHaltestelle.value,
      gewaehltePeriode.value,
      dayType.value,
      // Der netzweite Stand ist feiner geschnitten als der der Haltestelle: Sein erster Tag
      // trifft dort genau einen.
      stand.value.ranges[0].valid_from,
    )
    auswahl.value = null
    spiegelUrl()
  } catch (e: unknown) {
    board.value = null
    error.value = meldung(e, 'Der Haltestellen-Editor konnte nicht geladen werden.')
  } finally {
    loadingBoard.value = false
  }
}

function spiegelUrl(): void {
  void router.replace({
    name: 'stop-links',
    query: {
      stop_group: gewaehlteHaltestelle.value ?? undefined,
      period: gewaehltePeriode.value ?? undefined,
      day_type: dayType.value,
      stand: gewaehlterStand.value ?? undefined,
    },
  })
}

function meldung(e: unknown, fallback: string): string {
  const antwort = (e as { response?: { data?: { error?: { message?: string } } } }).response
  return antwort?.data?.error?.message ?? fallback
}

async function waehleHaltestelle(id: number): Promise<void> {
  gewaehlteHaltestelle.value = id
  // Ein anderer Halt hat andere Linien — ein mitgeschleppter Linienfilter zeigte dort nichts.
  lineFilter.value = []
  startingLineFilter.value = null
  leereBereich()
  // Der Stand bleibt: Er ist netzweit gewaehlt, nicht je Haltestelle.
  await ladeBoard()
}

async function verknuepfe(fromTripId: number, toTripId: number): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    const ergebnis = await createTripLink({
      kind: 'link',
      from_trip_id: fromTripId,
      to_trip_id: toTripId,
      through_run: neuerAnschluss.value === 'durchlauf',
    })
    hinweise.value = ergebnis.warnings

    // Zwei verknuepfte Fahrten sind dasselbe Fahrzeug, also derselbe Kurs. Wurde er dabei
    // uebertragen, sagen wir das — sonst wirkt es, als haette die App etwas eigenmaechtig getan.
    if (ergebnis.course !== null && ergebnis.course_trips_assigned > 0) {
      erfolg.value = `Kurs ${ergebnis.course.number} auf ${ergebnis.course_trips_assigned} weitere Fahrten des Umlaufs übertragen.`
    }

    // Beide Seiten trugen dieselbe Nummer in zwei Umlaeufen — jetzt einer. Sagen, sonst wirkt
    // es, als waere ein Umlauf verschwunden.
    if (ergebnis.course !== null && ergebnis.course_merged.length > 0) {
      erfolg.value =
        `Kurs ${ergebnis.course.number}: Beide Seiten trugen dieselbe Nummer — ` +
        `${ergebnis.course_merged.length === 1 ? 'der zweite Umlauf wurde' : 'die weiteren Umläufe wurden'} ` +
        'zu einem zusammengeführt.'
    }

    await ladeNachEntscheidung()
  } catch (e: unknown) {
    error.value = meldung(e, 'Der Anschluss konnte nicht angelegt werden.')
  } finally {
    busy.value = false
  }
}

async function markiere(tripId: number, kind: 'start' | 'end'): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    // Bewusst **ohne** `depot_id`: Fehlt das Feld, schlaegt die Engine den Hof aus der
    // Haltestelle vor. Ein mitgeschicktes `null` hiesse dagegen „bewusst offen" und
    // unterdrueckte die Automatik.
    const ergebnis = await createTripLink(
      kind === 'start' ? { kind, to_trip_id: tripId } : { kind, from_trip_id: tripId },
    )

    // Wurde der Hof dabei von selbst gesetzt, sagen wir das — sonst wirkt es, als haette die
    // App etwas eigenmaechtig getan.
    if (ergebnis.depot !== null) {
      erfolg.value = `Betriebshof ${ergebnis.depot.name} aus der Haltestelle übernommen.`
    }

    await ladeNachEntscheidung()
  } catch (e: unknown) {
    error.value = meldung(e, 'Die Entscheidung konnte nicht gespeichert werden.')
  } finally {
    busy.value = false
  }
}

async function setzeKurs(tripId: number, nummer: string): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    const ergebnis = await assignCourse(tripId, nummer)

    erfolg.value =
      ergebnis.trips_assigned > 1
        ? `Kurs ${ergebnis.course?.number} gilt jetzt für ${ergebnis.trips_assigned} Fahrten dieses Umlaufs.`
        : `Kurs ${ergebnis.course?.number} gesetzt.`

    if (ergebnis.course?.duplicate) {
      hinweise.value = [
        {
          code: 'course_conflict',
          message: `Die Nummer ${ergebnis.course.number} trägt bereits ein anderer Umlauf.`,
        },
      ]
    }

    await ladeBoard()
  } catch (e: unknown) {
    error.value = meldung(e, 'Der Kurs konnte nicht gesetzt werden.')
  } finally {
    busy.value = false
  }
}

async function loeseKurs(tripId: number): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    await detachCourse(tripId)
    await ladeBoard()
  } catch (e: unknown) {
    error.value = meldung(e, 'Der Kurs konnte nicht gelöst werden.')
  } finally {
    busy.value = false
  }
}

async function loese(linkId: number): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    await deleteTripLink(linkId)
    await ladeNachEntscheidung()
  } catch (e: unknown) {
    error.value = meldung(e, 'Die Entscheidung konnte nicht gelöst werden.')
  } finally {
    busy.value = false
  }
}

/**
 * Wende oder Durchlauf umschalten (KURSE §2 K10). Der Anschluss bleibt stehen — und mit ihm
 * die Kursnummer —, nur seine Gewissheit aendert sich.
 */
async function schalteDurchlauf(linkId: number, throughRun: boolean): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    await setTripLinkThroughRun(linkId, throughRun)
    await ladeBoard()
  } catch (e: unknown) {
    error.value = meldung(e, 'Wende oder Durchlauf konnte nicht gesetzt werden.')
  } finally {
    busy.value = false
  }
}

/**
 * Den Betriebshof einer Betriebsfahrt setzen — `null` laesst ihn wieder offen.
 *
 * Getrennt vom Markieren, weil es die uebliche Reihenfolge ist: Erst wird markiert — das ist
 * die Aussage, die zaehlt —, der Hof kommt dazu, sobald er feststeht.
 */
async function setzeBetriebshof(linkId: number, depotId: number | null): Promise<void> {
  busy.value = true
  error.value = null
  hinweise.value = []
  erfolg.value = null

  try {
    await setTripLinkDepot(linkId, depotId)
    await ladeBoard()
  } catch (e: unknown) {
    error.value = meldung(e, 'Der Betriebshof konnte nicht gesetzt werden.')
  } finally {
    busy.value = false
  }
}

/** Eine Linie zu- oder abwaehlen. Keine mehr gewaehlt heisst wieder „Alle". */
function schalteLinie(linie: string): void {
  lineFilter.value = lineFilter.value.includes(linie)
    ? lineFilter.value.filter((l) => l !== linie)
    : [...lineFilter.value, linie]

  // Ein anderer Filter zeigt einen anderen Ausschnitt — eine Markierung darin waere Zufall.
  leereBereich()
}

/**
 * Eine Linie der Abfahrten zu- oder abwaehlen. Der erste Klick loest die Kopplung: Ausgangspunkt
 * ist dann, was bis eben von der Ankunft uebernommen war.
 */
function schalteAbfahrtsLinie(linie: string): void {
  const basis = startingLineFilter.value ?? [...lineFilter.value]
  startingLineFilter.value = basis.includes(linie) ? basis.filter((l) => l !== linie) : [...basis, linie]
  leereBereich()
}

function setzeAbfahrtFilter(wert: string[] | null): void {
  startingLineFilter.value = wert
  leereBereich()
}

// ---------------------------------------------------------------- Bereichsmodus

/**
 * Als was ein Einzelklick den Anschluss anlegt (KURSE §2 K10). Wende ist die Vorgabe — sie ist
 * netzweit der Normalfall. An einem Tauschpunkt einmal umgestellt, gilt es fuer jeden weiteren
 * Klick, statt jeden Anschluss einzeln umzuschalten.
 */
const neuerAnschluss = ref<'wende' | 'durchlauf'>('wende')

// Eine andere Haltestelle ist meist eine Endstelle — der Durchlauf soll nicht mitwandern.
watch(gewaehlteHaltestelle, () => {
  neuerAnschluss.value = 'wende'
})

const autoModus = ref(false)
const bereichVon = ref<number | null>(null)
const bereichBis = ref<number | null>(null)

function leereBereich(): void {
  bereichVon.value = null
  bereichBis.value = null
}

function schalteAutoModus(): void {
  autoModus.value = !autoModus.value
  leereBereich()
  // Die beiden Bedienarten duerfen nie gleichzeitig scharf sein: Im Bereichsmodus waere eine
  // stehengebliebene Einzelauswahl ein Klick vom ungewollten Anschluss entfernt.
  auswahl.value = null
}

/**
 * Erster Klick setzt den Start, zweiter das Ende, dritter beginnt neu. Ein Klick auf den
 * gesetzten Start hebt ihn auf — so kommt man ohne Umweg aus einem Fehlgriff heraus.
 */
function waehleBereich(tripId: number): void {
  if (bereichVon.value === null) {
    bereichVon.value = tripId
    return
  }

  if (bereichBis.value === null) {
    if (bereichVon.value === tripId) {
      bereichVon.value = null
      return
    }
    bereichBis.value = tripId
    return
  }

  bereichVon.value = tripId
  bereichBis.value = null
}

/** Der Ausschnitt fuer den Mengen-Lauf; `null`, solange der Bereich unvollstaendig ist. */
const autoParams = computed<AutoLinkParams | null>(() => {
  if (
    gewaehlteHaltestelle.value === null ||
    gewaehltePeriode.value === null ||
    bereichVon.value === null ||
    bereichBis.value === null
  ) {
    return null
  }

  return {
    stop_group: gewaehlteHaltestelle.value,
    period: gewaehltePeriode.value,
    day_type: dayType.value,
    // Der Stand **der Haltestelle**, wie ihn das Board gewaehlt hat — der Mengen-Lauf kennt nur den.
    stand: board.value?.stand?.index ?? null,
    from_trip_id: bereichVon.value,
    to_trip_id: bereichBis.value,
    lines: lineFilter.value,
    // Eigene Auswahl rechts. „Alle" gegen eine eingeschraenkte Ankunft muss ausdruecklich
    // mitgehen: Ein leeres Array kommt in der Query nicht an und hiesse dort „wie die Ankunft".
    starting_lines:
      startingLineFilter.value === null
        ? undefined
        : startingLineFilter.value.length === 0
          ? linienAmHalt.value
          : startingLineFilter.value,
    mode: modeFilter.value,
  }
})

async function autoFertig(ergebnis: AutoLinkResult): Promise<void> {
  hinweise.value = []

  erfolg.value =
    ergebnis.action === 'link'
      ? `${ergebnis.summary.created} Anschlüsse angelegt, ${ergebnis.summary.skipped} übersprungen.` +
        (ergebnis.summary.courses_unified > 0
          ? ` Dabei wurde die Kursnummer auf ${ergebnis.summary.courses_unified} weitere Fahrten übertragen.`
          : '') +
        (ergebnis.summary.courses_merged > 0
          ? ` ${ergebnis.summary.courses_merged} Umläufe mit gleicher Nummer wurden zusammengeführt.`
          : '')
      : `${ergebnis.summary.removed} Anschlüsse aufgelöst. Die Kursnummern bleiben an beiden Kettenhälften stehen.`

  if (ergebnis.summary.course_conflicts > 0) {
    hinweise.value = [
      {
        code: 'course_conflict',
        message:
          `Bei ${ergebnis.summary.course_conflicts} Übergängen trugen beide Ketten bereits verschiedene ` +
          'Kursnummern. Es wurde nichts überschrieben — die richtige ist von Hand einzutragen.',
      },
    ]
  }

  leereBereich()
  await ladeNachEntscheidung()
}

watch([gewaehltePeriode, dayType], async () => {
  if (loading.value) {
    return
  }
  // Perioden und Fahrplantypen haben je eigene Versionsstände und je eigene Linien.
  gewaehlterStand.value = null
  lineFilter.value = []
  startingLineFilter.value = null
  leereBereich()
  await Promise.all([ladeHaltestellen(), ladeStaende()])
  await ladeBoard()
})

// Ein anderes Verkehrsmittel zeigt einen anderen Ausschnitt — eine Markierung darin waere
// Zufall, und ein mitgeschleppter Linienfilter zeigte dort nichts. Es faltet auch die Stände
// mit: Ein Versionswechsel einer Buslinie zerschneidet den Tram-Stand nicht.
watch(modeFilter, async () => {
  lineFilter.value = []
  startingLineFilter.value = null
  leereBereich()
  if (loading.value) {
    return
  }
  gewaehlterStand.value = null
  await ladeStaende()
  await ladeBoard()
})

watch(gewaehlterStand, (neu, alt) => {
  if (loading.value || neu === alt || alt === null) {
    return
  }
  leereBereich()
  void ladeBoard()
})
</script>

<template>
  <div class="min-h-full bg-slate-100">
    <AppHeader />

    <main class="mx-auto max-w-6xl px-6 py-8">
      <h1 class="text-2xl font-semibold text-slate-900">Anschlüsse</h1>
      <p class="mt-1 max-w-3xl text-sm text-slate-600">
        Hier entstehen die Umläufe: Fahrten, die an einer Haltestelle enden, werden mit Fahrten verknüpft, die dort
        beginnen — auch über Linien hinweg, denn eine 1 wird in Sudenburg durchaus zur 13. Beginnt oder endet eine
        Kette bewusst ohne Anschluss, ist das eine Betriebsfahrt und wird als solche festgehalten. Das ist etwas
        anderes als „noch nicht gepflegt“. An einer solchen Marke steht der
        <RouterLink to="/betriebshoefe" class="underline underline-offset-2">Betriebshof</RouterLink> — von selbst,
        wenn die Haltestelle einem zugeordnet ist, sonst von Hand und freiwillig: An einer Endstelle ohne
        zugeordneten Hof steht er oft nicht fest.
      </p>

      <p v-if="loading" class="mt-4 text-sm text-slate-500">Wird geladen …</p>

      <template v-else>
        <p v-if="error" class="mt-4 rounded-md bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

        <p v-if="erfolg" class="mt-4 rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-900">
          {{ erfolg }}
        </p>

        <ul v-if="hinweise.length" class="mt-4 space-y-1">
          <li
            v-for="hinweis in hinweise"
            :key="hinweis.code"
            class="rounded-md bg-amber-50 px-4 py-2 text-sm text-amber-900"
          >
            {{ hinweis.message }}
          </li>
        </ul>

        <!-- Auswahl: Verkehrsmittel, Periode, Fahrplantyp → Versionsstand → Haltestelle -->
        <div class="mt-6 rounded-lg bg-white p-4 shadow-sm">
          <!-- Alles, was die Liste darunter bestimmt, steht ueber ihr: Verkehrsmittel,
               Periode und Fahrplantyp entscheiden, welche Haltestellen ueberhaupt in Frage
               kommen und wie viel dort noch offen ist. -->
          <div class="flex flex-wrap items-end gap-6">
            <div>
              <label class="block text-xs font-medium uppercase tracking-wide text-slate-500">Verkehrsmittel</label>
              <div class="mt-1 flex flex-wrap gap-1 rounded-lg bg-slate-200/60 p-1">
                <button
                  v-for="mittel in ([null, 'tram', 'bus'] as const)"
                  :key="mittel ?? 'alle'"
                  type="button"
                  class="rounded-md px-3 py-1 text-sm transition"
                  :class="
                    modeFilter === mittel
                      ? 'bg-white font-medium text-slate-900 shadow-sm'
                      : 'text-slate-600 hover:bg-white/60'
                  "
                  @click="modeFilter = mittel"
                >
                  {{ mittel === null ? 'Alle' : mittel === 'tram' ? 'Tram' : 'Bus' }}
                </button>
              </div>
            </div>

            <div>
              <label class="block text-xs font-medium uppercase tracking-wide text-slate-500">Periode</label>
              <select
                v-model.number="gewaehltePeriode"
                class="mt-1 rounded-md border border-slate-300 px-3 py-1.5 text-sm focus:border-slate-800 focus:outline-none"
              >
                <option v-for="periode in perioden" :key="periode.id" :value="periode.id">
                  {{ periodOptionLabel(periode) }}
                </option>
              </select>
            </div>

            <div>
              <label class="block text-xs font-medium uppercase tracking-wide text-slate-500">Fahrplantyp</label>
              <div class="mt-1 flex flex-wrap gap-1 rounded-lg bg-slate-200/60 p-1">
                <button
                  v-for="typ in FAHRPLAN_TYPEN"
                  :key="typ.value"
                  type="button"
                  class="rounded-md px-3 py-1 text-sm transition"
                  :class="
                    dayType === typ.value
                      ? 'bg-white font-medium text-slate-900 shadow-sm'
                      : 'text-slate-600 hover:bg-white/60'
                  "
                  @click="dayType = typ.value"
                >
                  {{ typ.label }}
                </button>
              </div>
            </div>
          </div>

          <!-- Der Stand steht vor der Haltestelle (KURSE §2 K7, 08.11.2026): Gepflegt wird Stand
               für Stand, und nur so ist ablesbar, wann einer fertig ist. -->
          <div class="mt-4">
            <label class="block text-xs font-medium uppercase tracking-wide text-slate-500">Versionsstand</label>
            <p v-if="staende.length === 0" class="mt-1 text-sm text-slate-500">
              In dieser Periode und diesem Fahrplantyp beginnt oder endet keine Fahrt{{
                modeFilter === null ? '' : modeFilter === 'tram' ? ' der Tram' : ' eines Busses'
              }}.
            </p>
            <template v-else>
              <p class="mt-1 max-w-3xl text-xs text-slate-500">
                Ein Stand ist ein Zeitraum, in dem keine Linie{{
                  modeFilter === null ? '' : modeFilter === 'tram' ? ' der Tram' : ' des Busses'
                }}
                ihren Fahrplan ändert. Anschlüsse gelten je Stand. Ein Stand kann mehrfach gelten: Nachtlinien fahren
                montags anders als Di–Fr, weil die Nacht von Sonntag auf Montag eine Sonntagnacht ist.
              </p>
              <div class="mt-1.5 flex flex-wrap gap-2">
                <button
                  v-for="st in staende"
                  :key="st.index"
                  type="button"
                  class="rounded-md border px-3 py-1.5 text-sm transition"
                  :class="
                    gewaehlterStand === st.index
                      ? 'border-slate-800 bg-white font-medium text-slate-900 ring-1 ring-slate-800'
                      : offeneImStand(st) > 0
                        ? 'border-slate-200 text-slate-700 hover:border-slate-400'
                        : 'border-emerald-200 bg-emerald-50/60 text-slate-600 hover:border-emerald-400'
                  "
                  @click="gewaehlterStand = st.index"
                >
                  {{ formatDate(st.valid_from) }} – {{ formatDate(st.valid_to) }}
                  <span v-if="st.ranges.length > 1" class="ml-1 text-xs text-slate-400">
                    {{ st.ranges.length }} Zeiträume
                  </span>
                  <span
                    v-if="offeneImStand(st) > 0"
                    class="ml-1 rounded bg-amber-100 px-1.5 text-xs font-semibold text-amber-900"
                  >
                    {{ offeneImStand(st) }} offen
                  </span>
                  <span v-else class="ml-1 text-xs font-semibold text-emerald-700">fertig ✓</span>
                </button>
              </div>
            </template>
          </div>

          <div v-if="stand" class="mt-4 flex flex-wrap items-center justify-between gap-3">
            <label class="block text-xs font-medium uppercase tracking-wide text-slate-500">Haltestelle</label>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input v-model="nurOffene" type="checkbox" />
              Nur mit offenen Anschlüssen
            </label>
          </div>
          <input
            v-if="stand"
            v-model="suche"
            type="search"
            placeholder="Haltestelle suchen …"
            class="mt-1 w-full max-w-sm rounded-md border border-slate-300 px-3 py-1.5 text-sm focus:border-slate-800 focus:outline-none"
          />

          <div v-if="stand" class="mt-2 flex flex-wrap gap-1.5">
            <!-- Was noch offen ist, tritt hervor; was erledigt ist, tritt zurueck. Die Zahl
                 zaehlt im gewaehlten Versionsstand. -->
            <button
              v-for="halt in gefiltert"
              :key="halt.id"
              type="button"
              class="rounded-md border px-2.5 py-1 text-sm transition"
              :class="
                gewaehlteHaltestelle === halt.id
                  ? 'border-slate-800 bg-slate-800 font-medium text-white'
                  : offeneAn(halt) > 0
                    ? 'border-amber-400 bg-amber-50 font-medium text-slate-900 hover:border-amber-600'
                    : 'border-slate-200 text-slate-400 hover:border-slate-400 hover:text-slate-700'
              "
              @click="waehleHaltestelle(halt.id)"
            >
              {{ halt.name }}
              <span
                v-if="offeneAn(halt) > 0"
                class="ml-1 text-xs font-semibold"
                :class="gewaehlteHaltestelle === halt.id ? 'opacity-80' : 'text-amber-800'"
                title="Noch offene Fahrten in diesem Versionsstand"
              >
                {{ offeneAn(halt) }}
              </span>
              <span v-else class="ml-1 text-xs opacity-60">fertig</span>
              <span v-if="halt.one_sided" class="ml-1 text-xs text-amber-600" title="Hier endet nur oder beginnt nur etwas">!</span>
            </button>
            <span v-if="gefiltert.length === 0" class="text-sm text-slate-500">
              <template v-if="nurOffene">
                In diesem Stand ist nichts mehr offen{{ modeFilter === null ? '' : modeFilter === 'tram' ? ' bei der Tram' : ' beim Bus' }} —
                nimm den Haken heraus, um die erledigten Haltestellen wieder zu sehen.
              </template>
              <template v-else>
                Keine Endstelle gefunden. Gezeigt werden nur Haltestellen, an denen Fahrten beginnen oder enden — an
                reinen Durchfahrts-Halten gibt es keine Umläufe zu pflegen.
              </template>
            </span>
          </div>

          <p v-if="verborgen > 0" class="mt-2 text-xs text-slate-500">
            {{ verborgen }} weitere {{ verborgen === 1 ? 'Haltestelle ist' : 'Haltestellen sind' }} durch den Filter
            ausgeblendet.
          </p>

        </div>

        <p v-if="stand === null" class="mt-6 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">
          Wähle zuerst einen Versionsstand.
        </p>

        <p v-else-if="haltestelleNichtImStand" class="mt-6 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">
          An der gewählten Haltestelle beginnt oder endet in diesem Versionsstand keine Fahrt{{
            modeFilter === null ? '' : modeFilter === 'tram' ? ' der Tram' : ' eines Busses'
          }}. Wähle eine andere Haltestelle oder einen anderen Stand.
        </p>

        <p v-else-if="gewaehlteHaltestelle === null" class="mt-6 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">
          Wähle eine Haltestelle, um die dort endenden und beginnenden Fahrten zu sehen. Gezeigt werden nur
          Endstellen — an reinen Durchfahrts-Halten gibt es keine Umläufe zu pflegen.
          <template v-if="einseitige > 0">
            <br />
            An {{ einseitige }} Haltestellen endet nur oder beginnt nur etwas (mit <strong>!</strong> markiert). Das
            heißt meist, dass der Gegen-Bahnsteig noch als eigene Haltestelle geführt wird — das lässt sich unter
            <RouterLink to="/haltestellen" class="underline underline-offset-2">Haltestellen</RouterLink> zuordnen.
            Bleibt es dabei, ist es eine Betriebsfahrt.
          </template>
        </p>

        <!-- Beim Nachladen bleibt das Board stehen und wird nur gedimmt. Wuerde es durch
             einen Ladehinweis ersetzt, faellt die Seitenhoehe zusammen und der Browser
             verliert die Scrollposition — genau dort, wo man gerade verknuepft hat. -->
        <p v-else-if="board === null && loadingBoard" class="mt-6 text-sm text-slate-500">
          Fahrten werden geladen …
        </p>

        <template v-else-if="board">
          <div class="mt-6 flex flex-wrap items-baseline justify-between gap-2">
            <div>
              <h2 class="text-lg font-medium text-slate-900">{{ board.stop_group.name }}</h2>
              <!-- Die Bahnsteige bleiben sichtbar: An einer Endstelle liegen Ankunft und
                   Abfahrt oft auf verschiedenen Punkten. -->
              <p v-if="board.stop_group.stops.length > 1" class="text-xs text-slate-500">
                {{ board.stop_group.stops.map((h) => h.name).join(' · ') }}
              </p>
              <!-- Der Stand der Haltestelle kann weiter reichen als der netzweite: Hier wechselt
                   womoeglich keine der beteiligten Linien, wo es anderswo im Netz eine tut. -->
              <p v-if="board.stand" class="text-xs text-slate-500">
                Fahrplan hier gültig
                <template v-for="(r, i) in board.stand.ranges" :key="r.valid_from">
                  <template v-if="i > 0">, </template>{{ formatDate(r.valid_from) }} – {{ formatDate(r.valid_to) }}
                </template>
              </p>
            </div>
            <!-- Die grosse Zahl folgt dem Verkehrsmittel: Wer die Strassenbahn abarbeitet,
                 soll seinen Fortschritt sehen. Die ganze Haltestelle steht klein dahinter —
                 der Pflegestand soll sich nicht schoenrechnen lassen, indem man etwas
                 ausblendet. -->
            <p class="text-sm" :class="offeneImMittel > 0 ? 'text-amber-800' : 'text-emerald-700'">
              {{
                offeneImMittel > 0
                  ? `Noch offen: ${offeneImMittel} ${modeFilter === null ? 'Fahrten' : modeFilter === 'tram' ? 'Tram-Fahrten' : 'Bus-Fahrten'}`
                  : modeFilter === null
                    ? 'Alle Fahrten an dieser Haltestelle sind entschieden.'
                    : `Alle ${modeFilter === 'tram' ? 'Tram' : 'Bus'}-Fahrten hier sind entschieden.`
              }}
              <span v-if="modeFilter !== null" class="text-slate-500">
                ({{ board.open_count }} an der ganzen Haltestelle)
              </span>
            </p>
          </div>

          <p
            v-if="board.ending.length === 0 && board.starting.length === 0"
            class="mt-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900"
          >
            An dieser Haltestelle beginnt und endet keine Fahrt — sie wird nur durchfahren. Umläufe entstehen an
            Endstellen; dort sind die Übergänge zu pflegen.
          </p>

          <p v-else-if="auswahl !== null" class="mt-4 rounded-md bg-emerald-50 px-4 py-2 text-sm text-emerald-900">
            Fahrt ausgewählt. Wähle rechts die Fahrt, mit der das Fahrzeug weiterfährt — oder klicke links erneut, um
            die Auswahl aufzuheben.
          </p>

          <div :class="loadingBoard ? 'pointer-events-none opacity-60 transition-opacity' : ''">
          <!-- Filter: An einem Umsteigepunkt liegen schnell 60 Fahrten nebeneinander. Wer
               eine Linie pflegt, will nur die sehen. -->
          <!-- Das Verkehrsmittel steht jetzt oben bei der Auswahl: Es entscheidet schon
               mit, welche Haltestellen ueberhaupt angeboten werden. Hier bleibt der
               Linienfilter, der nur innerhalb einer Haltestelle Sinn ergibt. -->
          <div v-if="board.ending.length || board.starting.length" class="mt-4 flex flex-col items-start gap-2">
            <div v-if="linienAmHalt.length > 1" class="flex flex-wrap items-center gap-1.5">
              <span class="w-20 text-xs uppercase tracking-wide text-slate-500">Ankunft</span>
              <button
                type="button"
                class="rounded-md border px-2.5 py-1 text-sm transition"
                :class="lineFilter.length === 0 ? 'border-slate-800 bg-slate-800 font-medium text-white' : 'border-slate-200 text-slate-700 hover:border-slate-400'"
                @click="lineFilter = []; leereBereich()"
              >
                Alle
              </button>
              <button
                v-for="linie in linienAmHalt"
                :key="linie"
                type="button"
                class="rounded-md border px-2.5 py-1 text-sm tabular-nums transition"
                :class="lineFilter.includes(linie) ? 'border-slate-800 bg-slate-800 font-medium text-white' : 'border-slate-200 text-slate-700 hover:border-slate-400'"
                @click="schalteLinie(linie)"
              >
                {{ linie }}
              </button>
            </div>
            <!-- Die Abfahrt folgt der Ankunft, bis hier selbst gewaehlt wird. Gekoppelt sind
                 ihre Knoepfe nur angedeutet: Sie zeigen, was gerade wirkt, ohne es zu besitzen. -->
            <div v-if="linienAmHalt.length > 1" class="flex flex-wrap items-center gap-1.5">
              <span class="w-20 text-xs uppercase tracking-wide text-slate-500">Abfahrt</span>
              <button
                type="button"
                class="rounded-md border px-2.5 py-1 text-sm transition"
                :class="startingLineFilter === null ? 'border-slate-800 bg-slate-800 font-medium text-white' : 'border-slate-200 text-slate-700 hover:border-slate-400'"
                @click="setzeAbfahrtFilter(null)"
              >
                wie Ankunft
              </button>
              <button
                type="button"
                class="rounded-md border px-2.5 py-1 text-sm transition"
                :class="
                  startingLineFilter !== null && startingLineFilter.length === 0
                    ? 'border-slate-800 bg-slate-800 font-medium text-white'
                    : 'border-slate-200 text-slate-700 hover:border-slate-400'
                "
                @click="setzeAbfahrtFilter([])"
              >
                Alle
              </button>
              <button
                v-for="linie in linienAmHalt"
                :key="linie"
                type="button"
                class="rounded-md border px-2.5 py-1 text-sm tabular-nums transition"
                :class="
                  abfahrtFilter.includes(linie)
                    ? startingLineFilter === null
                      ? 'border-slate-400 bg-slate-100 text-slate-700'
                      : 'border-slate-800 bg-slate-800 font-medium text-white'
                    : 'border-slate-200 text-slate-700 hover:border-slate-400'
                "
                @click="schalteAbfahrtsLinie(linie)"
              >
                {{ linie }}
              </button>
            </div>
            <label class="flex items-center gap-2 text-sm text-slate-700">
              <input v-model="nurUnentschiedene" type="checkbox" class="rounded border-slate-300" />
              Entschiedene ausblenden
            </label>
          </div>

          <p v-if="linienAmHalt.length > 1" class="mt-1.5 max-w-3xl text-xs text-slate-500">
            Ankunft und Abfahrt lassen sich getrennt wählen — morgens die 1 → 13, mittags 1 → 1. Ohne eigene Wahl folgt
            die Abfahrt der Ankunft; mehrere Linien gleichzeitig bleiben möglich.
          </p>

          <!-- Der Mengen-Lauf. Bewusst ein eigener Modus: Solange er aus ist, verhält sich der
               Editor wie bisher, und ein Klick links ist ein Klick links. -->
          <div class="mt-3 flex flex-wrap items-center gap-3">
            <button
              type="button"
              class="rounded-md border px-3 py-1.5 text-sm transition"
              :class="
                autoModus
                  ? 'border-emerald-600 bg-emerald-600 font-medium text-white'
                  : 'border-slate-300 text-slate-700 hover:border-slate-500'
              "
              @click="schalteAutoModus"
            >
              {{ autoModus ? 'Bereichsmodus beenden' : 'Mehrere auf einmal …' }}
            </button>
            <p v-if="!autoModus" class="max-w-2xl text-xs text-slate-500">
              Wenn an dieser Haltestelle immer dieselbe Bahn die nächste Abfahrt übernimmt, lässt sich das für einen
              Zeitraum in einem Zug setzen — statt jeden Übergang einzeln zu klicken.
            </p>
          </div>

          <!-- Einzelklick: als Wende oder als Durchlauf anlegen. Nachtraeglich schaltet der Chip am
               Anschluss um. -->
          <div v-if="!autoModus" class="mt-3 flex flex-wrap items-center gap-3">
            <span class="text-xs font-medium uppercase tracking-wide text-slate-500">Neuer Anschluss als</span>
            <div class="flex gap-1 rounded-lg bg-slate-200/60 p-1">
              <button
                v-for="art in [
                  { wert: 'wende', label: 'Wende' },
                  { wert: 'durchlauf', label: 'Durchlauf' },
                ] as const"
                :key="art.wert"
                type="button"
                class="rounded-md px-3 py-1 text-sm transition"
                :class="
                  neuerAnschluss === art.wert
                    ? art.wert === 'durchlauf'
                      ? 'bg-sky-600 font-medium text-white shadow-sm'
                      : 'bg-white font-medium text-slate-900 shadow-sm'
                    : 'text-slate-600 hover:bg-white/60'
                "
                @click="neuerAnschluss = art.wert"
              >
                {{ art.label }}
              </button>
            </div>
            <p class="max-w-xl text-xs text-slate-500">
              Durchlauf, wo die Bahn nur kurz hält und am selben Halt weiterfährt (City Carré, Listemannstraße) —
              eine Sichtung davor gilt dann auch danach.
            </p>
          </div>

          <AutoLinkPanel
            v-if="autoModus"
            :params="autoParams"
            :lines="linienVerzeichnis"
            :busy="busy"
            @done="autoFertig"
            @fehler="error = $event"
          />

          <StopLinkBoard
            :board="board"
            :lines="linienVerzeichnis"
            :selected="auswahl"
            :busy="busy"
            :mode-filter="modeFilter"
            :line-filter="lineFilter"
            :starting-line-filter="abfahrtFilter"
            :hide-decided="nurUnentschiedene"
            :range-mode="autoModus"
            :range-from="bereichVon"
            :range-to="bereichBis"
            :depots="betriebshoefe"
            @range-pick="waehleBereich"
            @set-depot="setzeBetriebshof"
            @select="auswahl = $event"
            @link="verknuepfe"
            @mark="markiere"
            @unlink="loese"
            @through-run="schalteDurchlauf"
            @assign-course="setzeKurs"
            @detach-course="loeseKurs"
          />
          </div>
        </template>
      </template>
    </main>
  </div>
</template>
