# Konzept: Kurse & Umläufe

> **Stand: 2026-09-21.** Konzept für die Umlauf-Ebene: welche Fahrten dasselbe Fahrzeug
> nacheinander fährt und welche Kursnummer dieser Umlauf trägt. Umsetzung als ROADMAP **I-14**,
> die Mengen-Läufe (K7–K9) als **I-15**.
> Die Sichtungs-API (I-04) liefert Kursnummern später **in dieses Gefüge hinein** — sie baut es nicht.

---

## TL;DR

- **Der Umlauf ist eine Kette verknüpfter Fahrten**, keine Eigenschaft einer einzelnen Fahrt.
  Gespeichert wird der Anschluss „Fahrt A endet an Haltestelle S → Fahrt B beginnt an S".
- **Die Haltestelle ist eine Ebene über dem Halt** (§2 K6). An einer Endstelle liegen Ankunft und
  Abfahrt oft auf verschiedenen Bahnsteigen — netzweit bei 64 von 104 Endstellen.
- **Ketten laufen über Linien hinweg.** Eine 1 wird in Sudenburg zur 13 — das ist der Normalfall,
  kein Sonderfall.
- **Eine Kette endet oder beginnt auch ohne Anschluss** (Ausrücken/Einrücken, Betriebsfahrt —
  besonders morgens). Das ist eine **bewusste Entscheidung**, die gespeichert wird, nicht die
  Abwesenheit einer Pflege. Nur so ist „noch nicht gepflegt" von „hier ist wirklich Schluss"
  unterscheidbar. An dieser Marke hängt **optional der Betriebshof** — Aus- und Einrückhof sind
  nicht zwangsläufig derselbe (§3.2).
- **Die Kursnummer ist ein Etikett an der Kette**, nicht an der Fahrt. Beim Linienwechsel bleibt
  sie erhalten; nur der Linien-Präfix der Anzeige wechselt: `1/03` → `13/03`.
- **Perioden und Versionen gelten durchgehend.** Eine Fahrt hängt an einer `line_version`, diese an
  einer Periode. Verknüpfung und Kurs erben diesen Bezug.
- **GTFS hilft hier nicht.** `trips.block_id` ist im gesamten gtfs.de-Feed `NULL`, `direction_id`
  ebenso. Die Umlauf-Ebene entsteht ausschließlich durch Pflege und später durch Sichtungen.

---

## 1. Begriffe

| Begriff | Bedeutung |
|---|---|
| **Fahrt** | Eine `consolidated_trip` — eine Linienfahrt von A nach B innerhalb einer `line_version` |
| **Anschluss** | Die Aussage „dasselbe Fahrzeug fährt nach Fahrt A die Fahrt B" |
| **Kette / Umlauf** | Die maximale Folge von Fahrten, die über Anschlüsse verbunden sind |
| **Ausrücken** | Die Kette beginnt hier ohne Vorgänger — das Fahrzeug kommt vom Betriebshof. In der Oberfläche heißt das **„Aus dem Betriebshof"** |
| **Einrücken** | Die Kette endet hier ohne Nachfolger — das Fahrzeug fährt in den Betriebshof. In der Oberfläche **„In den Betriebshof"** |

Die Fachbegriffe bleiben im Modell und in den Kommentaren; die Oberfläche schreibt die Richtung
aus. „Ein-" und „Ausrücken" unterscheiden sich um einen Buchstaben und bezeichnen entgegengesetzte
Fahrten — an einem Knopf, der eine Entscheidung festschreibt, ist das zu wenig Abstand.
| **Kurs / Kursnummer** | Die am Fahrzeug angeschlagene Bezeichnung des Umlaufs, z. B. `03` |
| **Betriebshof** | Der Ort, aus dem ausgerückt und in den eingerückt wird. Magdeburg hat drei: Nord und Westerhüsen (Tram), Kroatenwuhne (Bus) — §3.2 |

Das Glossar in `SPEC.md` §2.1 setzte „Umlauf" mit `block_id` gleich. Das trägt nicht: Das Feld ist
leer, und der Umlauf ist hier ein gepflegtes Faktum, kein importiertes.

---

## 2. Entscheidungen (20.09.2026)

### K1 — Beim Linienwechsel bleibt die Nummer

Wechselt ein Fahrzeug in Sudenburg von der Linie 1 auf die Linie 13, behält es seine Kursnummer.
Angezeigt wird sie je Fahrt mit dem Präfix der jeweiligen Linie: `1/03`, dann `13/03`.

**Folge:** Die Kursnummer gehört dem **Umlauf**, nicht der Linie. Gespeichert wird sie einmal an
der Kette, nicht an jeder Fahrt.

### K2 — Die Verkettung führt

Zwei Wege führen zum selben Ziel: Man kann je Fahrt eine Kursnummer eintragen und die Kette daraus
ableiten, oder man verkettet die Fahrten und hängt die Nummer an die Kette. **Entschieden: die
Verkettung führt.**

Begründung: Nur die Verkettung kann den Betriebsfahrt-Fall ausdrücken. „Diese Fahrt beginnt den
Umlauf" ist eine Aussage über einen Übergang, nicht über eine Nummer — und ohne sie ließe sich
eine ungepflegte Fahrt nicht von einer bewusst offen gelassenen unterscheiden. Außerdem hängt die
Kette nicht davon ab, dass überhaupt schon eine Nummer bekannt ist: Der Haltestellen-Editor ist
benutzbar, bevor die erste Kursnummer vergeben wird.

### K3 — Die Kursnummer ist je Linie eindeutig, nicht netzweit

**Geklärt am 21.09.2026 am Realbestand.** Die Kursnummer ist nur je Linie beziehungsweise je
Linienkombination eindeutig: Die „2" der Linie 8 und die „2" der Linie 6 sind zwei verschiedene
Umläufe. Aus K1 folgt lediglich, dass ein Umlauf seine Nummer über einen Linienwechsel hinweg
behält — nicht, dass die Nummer netzweit nur einmal vorkommt.

Anlass war ein Fehlverhalten: Die erste Fassung suchte beim Eintippen einer Nummer netzweit nach
`(period_id, day_type, number)` und hängte damit eine 8er-Kette an den bestehenden Umlauf „2" der
Linie 6. Entstanden war ein Umlauf über zwei Linien, die an keiner Stelle verknüpft sind.

**Entschieden: kein Unique-Index, aber ein linienbezogenes Nachschlagen.** Beim Eintippen einer
Nummer wird ein bestehender Kurs nur dann wiederverwendet, wenn er mindestens **eine Linie mit der
Kette gemeinsam** hat; sonst entsteht ein neuer Kurs. Geprüft wird auf Überschneidung, nicht auf
Gleichheit der Linienmengen — eine Kette wächst: Liegt Kurs `1/03` heute nur auf der 1 und hängt
morgen eine 13er-Fahrt daran, muss das nächste Eintippen auf der 1 weiterhin denselben Umlauf
treffen.

Ein Unique-Index bleibt aus, weil die tragfähige Bedingung („dieselbe Nummer auf einander
berührenden Linien") keine Spaltenkombination ist — die Linienmenge eines Kurses steht in
`course_trips` und ändert sich mit jeder Verknüpfung. Die Prüfung gehört deshalb in den Service.
Als **Dublette** gemeldet wird entsprechend nur, was sich wirklich widerspricht: dieselbe Nummer
auf überschneidenden Linien (führende Nullen zählen nicht, „3" = „03"). Zwei Nummern „2" auf 6 und 8 sind der Normalfall und lösen keine
Warnung mehr aus. Ein Kurs **ohne Fahrten** zählt nicht (geändert 02.10.2026): Er hängt an keiner
Linie, widerspricht also keinem Kurs — vorher markierte ein einziger leerer „1" sämtliche Umläufe
„1" des Strangs. Leere Kurse zeigt die Kurs-Übersicht stattdessen gesondert, mit Löschknopf.

Dies **korrigiert die Annahme E2** in `MDKURSTRACKER_REQUIREMENTS.md` („Umlauf =
`(line, course_number, service_date)`"). Ein Umlauf kann mehrere Linien umfassen; das Tripel
identifiziert ihn nicht.

### K4 — Versionswechsel überträgt nichts von selbst

Legt ein Import eine neue `line_version` an, bleibt die Pflege unangetastet. Im Admin gibt es einen
Knopf „Kurse und Anschlüsse aus Version N−1 übernehmen" mit Vorschau.

Begründung: Eine neue Version bedeutet, dass sich Zeiten geändert haben. Ob ein Anschluss das
überlebt, hängt an der Wendezeit — eine um zehn Minuten verschobene Abfahrt kann ihn unmöglich
machen. Eine automatische Übernahme würde solche Fälle stillschweigend fortschreiben. Der Knopf
macht die Übernahme zu einer datierten Entscheidung und zeigt vorher, was sie bewirkt.

Dies präzisiert FAHRPLANPERIODEN §4.6 („betroffene Kurszuordnungen als *stale* markieren"): Sie
werden nicht markiert, sondern gar nicht erst übertragen; die Vorschau übernimmt die Rolle der
Markierung.

### K5 — Der Haltestellen-Editor arbeitet auf Periode + Fahrplantyp

Nicht auf einem Datum. Das hält ihn im Versions-Denken des übrigen Admin-Bereichs.

**Dabei entsteht eine Mehrdeutigkeit, die gelöst werden muss:** Innerhalb einer Periode kann eine
Linie mehrere Versionen mit verschiedenen Gültigkeits-Intervallen haben. An einem Umsteigepunkt
stehen Linie 1 und Linie 13 dann womöglich auf verschiedenen Ständen, und „Periode + Fahrplantyp"
benennt keinen eindeutigen Fahrplan.

**Lösung: der Versionsstand.** Der Perioden-Zeitraum wird an allen Intervallgrenzen der beteiligten
Versionen zerschnitten; aufeinanderfolgende Abschnitte mit identischer Versionsmenge werden wieder
verschmolzen. Übrig bleiben die Abschnitte, in denen sich am beteiligten Fahrplan nichts ändert.
Der Editor bietet sie als dritten Selektor an, beschriftet mit ihrem Datumsbereich. (Seit
08.11.2026 netzweit und **vor** der Haltestelle — siehe K7, „Aufgehoben am 08.11.2026".)

### K6 — Die Haltestelle ist eine eigene Ebene über dem Halt

**Entschieden 20.09.2026, nachdem die erste Fassung am Realbestand scheiterte.**

Der Editor verlangte ursprünglich, dass die endende und die beginnende Fahrt **denselben** Halt
berühren. Am Netz trägt das nicht:

| Befund | Zahl |
|---|---|
| Halte, an denen überhaupt eine Fahrt beginnt oder endet | 104 von 631 |
| davon **einseitig** — es endet nur oder beginnt nur | **64** |
| Anteil aller Fahrt-Endpunkte an einseitigen Halten | **54,6 %** |
| einseitige Halte mit namensgleichem Gegenstück | 49, in 14–99 m (Median 38 m) |

An „Herrenkrug" enden die Fahrten auf dem einen Bahnsteig und beginnen **72 m weiter** auf dem
anderen. Die Konsolidierung trennt die beiden zu Recht — sie verschmilzt nur bei ≤ 12 m und
gleichem Namen (FAHRPLANPERIODEN §5.1), und diese Schwelle ist am Bestand gemessen. Für die
Halt-*Identität* ist sie richtig; für den *Betrieb* ist sie zu eng.

Deshalb eine zweite Ebene: die **Haltestelle** (`stop_groups`) als Betriebspunkt. Die
Konsolidierung bleibt unangetastet.

- **Automatisch** über den normalisierten Namen. Das deckt den Regelfall ab — am Realbestand
  werden daraus 631 Halte → 315 Haltestellen, und die einseitigen Endstellen fallen von **64 auf 14**.
- **Von Hand** für den Rest. „Rothensee" und „Rothensee (Schleife)" sind dieselbe Haltestelle,
  heißen aber verschieden; ebenso „Buckau (Wasserwerk)" ↔ „… Wendeschl." und „ZOB" ↔ „ZOB Hst. 2".
- Eine Zuordnung von Hand ist **geschützt**: Der Namensabgleich nimmt sie nicht zurück, sonst wäre
  jede Pflege beim nächsten Import verloren.

**Keine reine Abstandsregel.** Sie wäre verlockend — 100 m deckten 55 der 64 Fälle — aber die
verbleibenden Abstände (201 m, 484 m, 612 m, 675 m) gehören zu **echten Betriebsfahrten**:
`Südring` → `Eiskellerplatz`, `Schleswiger Straße` → `Westerhüsen (Betriebshof)`. Die sollen als
Aus- und Einrücken festgehalten und nicht zu einer Haltestelle verschmolzen werden. Der Abstand
dient deshalb nur als **Vorschlag** im Editor (Umkreis 350 m), nie als Automatik.

### K7 — FIFO paart, der Mensch begrenzt

**Entschieden 21.09.2026.** An einer Endstelle mit Takt wiederholt sich derselbe Übergang über einen
Morgen hinweg dutzendfach: Die Bahn kommt an und übernimmt die nächste Abfahrt. Das je Übergang von
Hand zu klicken ist Fleißarbeit ohne eigene Aussage. Der Haltestellen-Editor bekommt deshalb einen
Mengen-Lauf über einen markierten Zeitraum.

**Gepaart wird nach FIFO:** Jede Ankunft im Bereich bekommt die früheste noch freie Abfahrt, deren
Wendezeit zwischen einer Mindest- und einer **Höchstwende** liegt. Die Obergrenze ist keine
Kosmetik, sondern der Abbruch — ohne sie griffe der Lauf in einer Taktlücke (Mittag, Betriebsende,
Bereichsrand) nach einer Abfahrt zwei Stunden später und behauptete einen Umlauf, den es nicht gibt.
Vorgabe `COURSE_MAX_TURNAROUND_MINUTES` = 20; bei den 10‑ und 20‑Minuten-Takten im Netz überspränge
ein größeres Fenster einen ganzen Taktzyklus. Je Lauf einstellbar.

**Die Grenzen setzt der Mensch, nicht die Automatik.** Das Muster bricht irgendwann — ab einer
bestimmten Uhrzeit wird der Linienwechsel eben doch gefahren. Deshalb markiert der Pflegende Start-
und Endfahrt, und deshalb **entscheidet sein Filter mit**: Verknüpft wird ausschließlich, was der
Filter zeigt. Der Linienfilter wurde dafür von Einfach- auf **Mehrfachauswahl** erweitert — 1 und 13
gemeinsam, die 6 daneben unberührt. Mit genau einer wählbaren Linie ließe sich der gewollte
Linienwechsel nur über „Alle" automatisieren, und damit liefen alle übrigen Linien mit.

**Ankunft und Abfahrt getrennt wählbar (20.10.2026).** Die Wechselsystematik der MVB wechselt über
den Tag: morgens wird an derselben Endstelle die 1 zur 13, mittags bleibt sie die 1. Mit einer
gemeinsamen Auswahl {1, 13} liefe 1 → 1 dort immer mit, wo 1 → 13 gemeint ist. Die rechte Spalte hat
deshalb eine eigene Auswahl (`starting_lines`); ohne eigene Wahl **folgt sie der Ankunft**, und es
verhält sich alles wie zuvor. Dazu blendet „Entschiedene ausblenden" Zeilen aus, an denen nichts
mehr offen ist — reine Anzeige, der Lauf fasst Entschiedenes ohnehin nicht an.

#### Die Auswahl arbeitet in Stufen: erst die Tram, dann der Bus

**Entschieden 22.09.2026.** Die Umlauf-Pflege läuft nicht netzweit gleichzeitig, sondern je
Verkehrsmittel: erst die Straßenbahn vollständig, dann die Busse. Deshalb steht die
Verkehrsmittel-Wahl **vor** der Haltestelle und nicht mehr unter dem Board — zusammen mit
Periode und Fahrplantyp, denn alle drei bestimmen, welche Haltestellen überhaupt in Frage
kommen.

Sie wirkt an drei Stellen:

| | |
|---|---|
| **Auswahlliste** | Nur Endstellen, an denen dieses Verkehrsmittel beginnt oder endet — bei Tram 25 von 60 |
| **Hervorhebung** | Haltestellen mit offenen Fahrten treten hervor und tragen ihre Zahl; erledigte treten zurück. Ein Haken blendet sie ganz aus |
| **Zählung im Editor** | „Noch offen: 22 Tram-Fahrten"; die ganze Haltestelle steht klein dahinter |

**Die Zählung im Editor folgt dem Verkehrsmittel — die Gesamtzahl bleibt daneben stehen.** Das
kehrt die frühere Regel um, nach der dort immer die ganze Haltestelle stand („der Pflegestand
soll sich nicht schönrechnen lassen"). Der Grund hält weiterhin, deshalb verschwindet die Zahl
nicht, sondern rückt in die Klammer: Sichtbar bleibt beides, groß ist die Stufe, an der gerade
gearbeitet wird. Dem **Linien**filter folgt sie dagegen nicht — wer einzelne Linien ausblendet,
will den Ausschnitt sehen, nicht den Pflegestand verkleinern.

**Die Zahl in der Auswahlliste zählt über die ganze Periode, nicht je Versionsstand.** Der Stand
entsteht erst beim Aufbau eines einzelnen Boards; ihn für alle 60 Endstellen zu rechnen hieße,
das je Haltestelle zu tun und bei jedem Standwechsel erneut. Sie kann deshalb höher liegen als
die im Editor — an der Listemannstraße 414 statt 240, wenn dort der zweite Stand gewählt ist.
Für die Frage, die die Liste beantwortet (*ist hier noch etwas zu tun?*), trägt das: Sie ist nie
fälschlich null.

**Dafür trägt jeder Versionsstand seine eigene Zahl.** Sonst wäre der Unterschied zwischen
beiden Zählungen nicht aufzulösen: Am Betriebshof Nord / AMROC war im Hauptstand alles
entschieden, die Liste meldete trotzdem eine offene Fahrt — eine N1 um 02:15, die zu einer
**Eintagsversion** gehörte (Nacht auf den Feiertag 03.10.2026). Sie lag in einem Stand, der
genau diesen einen Tag umfasst, und ohne die Zahl am Stand-Knopf wäre sie nur durch Durchklicken
aller Stände zu finden gewesen. Ist der gezeigte Stand fertig und ein anderer nicht, sagt der
Editor das ausdrücklich und verlinkt dorthin.

**Aufgehoben am 08.11.2026 — erst der Stand, dann die Haltestelle.** Die beiden Absätze oben
beschreiben die Fassung, in der der Stand je Haltestelle gefaltet wurde und erst im Board
erschien. In der Praxis wird aber Stand für Stand gepflegt, und dabei war nirgends ablesbar,
wann ein Stand fertig ist: Die Liste zählte über die Periode, die Stände gab es nur je
Haltestelle. Seither faltet die Engine die Stände **netzweit** — über alle Versionen der
Periode, des Fahrplantyps und des Verkehrsmittels (`GET /api/v1/admin/stop-links/stands`). Die
Reihenfolge lautet Verkehrsmittel, Periode, Fahrplantyp → **Versionsstand** → Haltestelle:

- Jeder Stand trägt seine offene Zahl; bei 0 steht „fertig".
- Die Zahl je Haltestelle zählt **in diesem Stand**, nicht mehr über die Periode. Eine
  Haltestelle, an der im Stand nichts beginnt oder endet, erscheint nicht.
- Das Board zeigt den Stand der Haltestelle, der den ersten Tag des netzweiten Stands enthält
  (`on=`). Der netzweite Stand ist mindestens so fein geschnitten wie jeder Stand einer
  Haltestelle, der Tag trifft deshalb genau einen.

Die Sorge von oben — den Stand für alle Endstellen zu rechnen — trägt nicht: Gefaltet wird
einmal netzweit, nicht je Haltestelle, und am Realbestand ergeben sich je Periode, Typ und
Verkehrsmittel nur **1 bis 5** Stände. Das Verkehrsmittel faltet mit: Ein Versionswechsel einer
Buslinie soll den Tram-Stand nicht zerschneiden.

Die Zahlen stimmen zwischen Leiste, Chip und Board überein, weil ein Anschluss nur an den Tagen
seiner beiden Versionen gilt ({@see TripLinkValidity::forLink}): Innerhalb eines netzweiten
Stands ändert sich keine beteiligte Version, ein Anschluss trägt dort also durchgehend oder
gar nicht. Die Zählregel steht an einer Stelle (`TripLinkValidity::openIn`).

Der Eintagsstand vom Betriebshof Nord bleibt dabei sichtbar — jetzt als eigener Knopf in der
Leiste, statt erst nach dem Öffnen der Haltestelle.

Eintagsstände dieser Art sind kein Ausnahmefall, sondern die Folge des offenen Punktes
„Nachtverkehr folgt eigenem Rhythmus" (ROADMAP): Die Nacht eines Betriebstags folgt nicht seinem
Fahrplantyp, sondern der Frage, ob der Folgetag ein Ruhetag ist.

**Je Versionsstand gilt höchstens eine Entscheidung je Fahrt.** Seit eine Fahrt mehrere
Anschlüsse tragen darf (§3), ist die Anzeige eine Auswahl: Der Editor zeigt den Anschluss, der
die Tage *dieses* Stands berührt. Gilt hier keiner, erscheint die Fahrt **offen** — und genau
das ist sie auch, denn an diesen Tagen fehlt ihr Nachfolger.

Maßgeblich sind dabei die Zeiträume des Stands, **nicht** die Vereinigung der Gültigkeiten
seiner Versionen: Ein Stand ist der Abschnitt, in dem genau diese Versionsmenge gilt, und seine
Versionen laufen darüber hinaus. Am City Carré umfasst der Stand 12.10.–15.10. vier Versionen,
von denen drei die ganze Periode über gelten — ihre Vereinigung wäre der ganze Zeitraum und
träfe jeden Anschluss.

**Die Kette ist dadurch eine Menge geworden, keine Folge.** Solange jede Fahrt höchstens einen
Nachfolger hatte, ließ sie sich „Vorgänger zuerst" aufzählen. Jetzt verzweigt sie sich am
Versionswechsel — beide Zweige gehören demselben Fahrzeug, aber nie demselben Tag. `chainFor()`
liefert deshalb alle zusammenhängenden Fahrten; wer eine Reihenfolge oder einen einzelnen Stand
braucht, gibt einen Zeitraum vor.

Für den **Kurs** ist die Menge das Richtige: Die Nummer ist das Etikett am Fahrzeug, nicht am
einzelnen Fahrplanstand (K2). Ob der Umlauf vor dem Wechseltag auf die 13 der alten und danach
auf die der neuen Version weiterfährt, ändert nichts daran, dass es dasselbe Fahrzeug ist — die
Nummer gilt für beide Zweige. Vorher fand die Kettenwanderung nur einen der beiden Nachfolger,
und welchen, entschied die Reihenfolge der Datenbankzeilen; der andere Zweig blieb ohne Nummer.

**Die Kursansicht bekommt denselben Versionsstand-Wähler wie der Anschlusseditor.** Sie zeigt
einen Umlauf als *eine* Folge; verzweigt er sich, stünden Fahrten beider Versionen
untereinander, als führe das Fahrzeug sie am selben Tag — und der Umlauf sähe doppelt so lang
aus, wie er ist. Gefaltet wird über die Versionen der Fahrten, die dort überhaupt erscheinen:
die der Umläufe, die diese Linie berühren. Auch die Anschlüsse werden beschnitten, sonst stünde
„verknüpft" an einer Stelle, an der das Fahrzeug an diesen Tagen gar nicht weiterfährt.

Die Faltung selbst ist dafür aus dem Haltestellen-Editor herausgelöst worden
({@see VersionStandService}): Sie ist keine Sache eines Editors mehr, sondern eine eigene
Ebene. Die Versionsmenge kommt vom Aufrufer — am Halt die Versionen, die ihn berühren, im
Umlauf die der beteiligten Fahrten.

Die **Linien** eines Umlaufs bleiben dabei die des ganzen Umlaufs, nicht die des Stands: Sonst
verschwände er aus einer Linie, nur weil er sie in diesem Stand nicht berührt.

**Die Übernahme (K4) trägt den Fall jetzt mit.** Ein Anschluss auf eine Fahrt außerhalb der
gewechselten Version landete bisher unter „blockiert" — die Gegenfahrt hing an der alten Fahrt,
und ein Fahrzeug hatte höchstens einen Vorgänger. Das gilt nicht mehr: Die Gegenfahrt bleibt,
wo sie ist, und bekommt einen **zweiten** Anschluss auf die Fahrt der neuen Version. Vor dem
Wechseltag fährt das Fahrzeug auf die alte weiter, danach auf die neue, und beides zugleich gilt
an keinem Tag.

Gelten beide Versionen dagegen an denselben Tagen, bleibt der bestehende Anschluss stehen: Er
wurde nach dem Wechsel gesetzt und ist die jüngere Aussage. Gemeldet wird das trotzdem — vorher
verschwand ein beim Schreiben übersprungener Eintrag stillschweigend, und `links_carried`
zählte ihn mit. In der Vorschau nennt die Zahl jetzt das Vorhaben, nach dem Anwenden die
Tatsachen.

Die **Nummernfolge** (K8) arbeitet über dieselbe Kette und erfasst damit beide Zweige. Am
Realbestand nachgemessen: Ein `clear` an der 2er-Fahrt vom City Carré nennt drei Fahrten —
sie selbst und beide 13er-Versionen — und führt die beiden Zweige als „außerhalb der
Markierung". Vor Stufe 2a hätte es einen der beiden übersehen und die Nummer dort
zurückgelassen.

Auch die **Zyklusprüfung** rechnet je Tag: Zwei Anschlüsse, die einander nie begegnen, können
das Fahrzeug an keinem Tag im Kreis fahren lassen. Das ist eher Absicherung als häufiger Fall —
ein Ring verlangt, dass jedes aufeinanderfolgende Paar gemeinsame Tage hat, und dann
überschneiden sich meist auch seine Enden.

Dieselbe Rechnung trägt die Zahlen: die je Stand, und die in der Auswahlliste. Dort gilt eine
Fahrt als offen, solange ihre Anschlüsse nicht **alle** ihre Tage abdecken — auch wenn schon
einer dranhängt. Nach der alten Zählung sähe eine Fahrt, die nach einem Versionswechsel einen
zweiten braucht, fertig aus, und die Haltestelle verschwände aus der Arbeitsliste.

#### Der Tauschpunkt — dort entscheidet der Halt, nicht die Zeit

**Entschieden 22.09.2026.** Manche Haltestellen sind keine Wendestelle, sondern ein *virtueller
Tauschpunkt*: Die Bahn hält kurz und fährt weiter, nur die Liniennummer wechselt. Am City Carré
sind das `1 ↔ 5` und `2 ↔ 13`, an der Listemannstraße `1 → 1`.

Dort versagt FIFO, und zwar nicht knapp: **Mehrere Fahrten kommen auf derselben Sekunde an und
fahren auf derselben Sekunde ab.** Am City Carré um 04:36 enden die 1 und die 5, um 04:38 beginnen
die 1 und die 5. Die Zeit unterscheidet nichts, also entscheidet der Stichentscheid — die
Datenbank-Id. Die paart `1 → 1` und `5 → 5`, und das ist zweimal die Kehrtwende: Die 1 käme vom
Hauptbahnhof und führe dorthin zurück. Auch eine Mindestwende von 0 ändert daran nichts, denn das
Zeitfenster ist gar nicht das Problem.

Was unterscheidet, ist der **Halt**:

| | endet an | | beginnt an |
|---|---|---|---|
| Ankunft 5 | Steig #268 | Abfahrt 1 | Steig #268 |
| Ankunft 1 | Steig #515 | Abfahrt 5 | Steig #515 |

Das Fahrzeug steht und fährt von dort weiter — es wechselt den Bahnsteig nicht. An einer
Endstelle tut es genau das Gegenteil. Der Lauf bekommt deshalb einen Schalter **Tauschpunkt**:
Gepaart wird nur, was an demselben Halt weiterfährt, an dem die Ankunft endet.

**Ein Schalter und keine Erkennung.** Ob eine Haltestelle so bedient wird, weiß der Pflegende; aus
den Daten ließe es sich nur schätzen. Geometrische Kriterien (kehrt die Fahrt in die Richtung
zurück, aus der sie kam?) wurden erwogen und verworfen — sie brauchen eine Winkelschwelle und
liegen damit immer irgendwo daneben. Die Halt-Gleichheit ist dagegen kein Urteil, sondern eine
Gleichheit auf `consolidated_trips`.

Am Realbestand nachgemessen, Mo–Fr über den ganzen Tag: City Carré 297 von 297 Ankünften mit genau
einem Kandidaten am selben Halt, davon **37 anders als heute** — das sind die Fehlpaarungen.
Listemannstraße 215 von 215 eindeutig und **null** Abweichungen, weil dort schon der
Gattungswechsel Tram/Bus trennt. Diesdorf als echte Endstelle: null Kandidaten am selben Halt, der
Schalter gehört dort nicht gesetzt und sagt das auch (`different_platform`).

An einer Wendeschleife mit nur einem Halt ist der Schalter folgenlos: Dort steht das Fahrzeug
tatsächlich am selben Punkt.

Geprüft wird je Paar dieselbe Zulässigkeit wie beim Einzelklick (§4) — nur bricht ein Nein den Lauf
nicht ab, sondern überspringt eine Zeile mit Begründung. Wird ein Kandidat abgewiesen, rückt der
nächste nach; erst wenn keiner trägt, erscheint der Grund. Beim ersten Nein aufzugeben ließe an
einer Haltestelle mit Tram und Bus die halbe Spalte liegen.

**Geprüft wird gegen den laufenden Plan, nicht nur gegen die Datenbank.** Die erst geplanten Paare
stehen im selben Kettengraphen; sonst vergäbe der Lauf dieselbe Abfahrt zweimal und liefe beim
Schreiben in den Unique-Constraint statt in eine Meldung.

Ein Sonderfall, der am Morgen regelmäßig auftritt und deshalb eigens gemeldet wird: Beim Übergang
vom Nacht- auf das Tagnetz trägt jede Seite die Betriebstag-Grenze **ihrer eigenen** Linie. Eine
N1-Ankunft um 05:00 sortiert hinter eine Abfahrt der Linie 1 um 05:20. „Keine Abfahrt in 20 Minuten"
schickte den Pflegenden hier einen Datenfehler suchen, den es nicht gibt.

### K8 — Die Nummernfolge läuft zyklisch über die markierten Spalten

**Entschieden 21.09.2026.** Häufig läuft eine Linie ihre Kurse in fester chronologischer Abfolge:
Die 6 fährt die Kurse 1–8, und bei gleichbleibendem Takt setzt sich das fort. Kennt der Pflegende
die Menge der Nummern, schreibt er sie über einen markierten Spaltenbereich der Fahrplan-Matrix
fort, statt jede Spalte einzeln zu tippen.

**Je Richtung.** Nur dort stehen die Fahrten in der Reihenfolge, in der die Nummern umlaufen — über
beide Richtungen hinweg wechselten sie einander ab und ergäben kein Muster. Die Richtung ist kein
Parameter, sondern folgt aus der markierten Startfahrt; liegt die zweite Markierung woanders, wird
abgewiesen.

**Führende Nullen folgen der Eingabe.** `01-08` ergibt `01`…`08`, `1-8` dagegen `1`…`8`.
`courses.number` ist `varchar(8)`; `03` und `3` sind zwei verschiedene Kurse, und geraten wird
nichts. Weicht die Schreibweise vom Bestand der Linie ab, erscheint ein Hinweis — keine Schranke.

**Geplant wird je Kette, nicht je Spalte** (folgt aus K2). Daraus folgt dreierlei: Eine Zuweisung
zieht Fahrten mit, die gar nicht markiert sind (Gegenrichtung, andere Linie der Kette) — sie stehen
als `outside_range` in der Vorschau, und die Zahl der betroffenen **Fahrten** ist größer als die der
Spalten. Die „trägt schon einen Kurs"-Prüfung liegt auf Kettenebene, weil eine Zuweisung sonst still
genau die Nummer wegschriebe, die geschont werden soll. Und sollen zwei Fahrten **derselben** Kette
verschiedene Nummern bekommen, wird die Kette gar nicht geschrieben: Sequenziell ausgeführt gewänne
willkürlich die letzte. Dieselbe Nummer mehrfach auf einer Kette ist dagegen der Normalfall eines
zyklischen Musters — das Fahrzeug kommt eben wieder.

### K9 — Auflösen und Entfernen sind zwei Richtungen, nicht eine

**Entschieden 21.09.2026.** Beide Mengen-Läufe bekommen einen Rückweg über dieselbe Markierung. Sie
sind aber **nicht spiegelbildlich**, und das ist keine Nachlässigkeit, sondern folgt aus K2:

| Aktion | Kette | Kursnummer |
|---|---|---|
| Anschlüsse **auflösen** | zerschnitten | bleibt — an **beiden** Hälften |
| Kursnummern **entfernen** | bleibt | entfernt, über die ganze Kette |

Das Auflösen lässt die Nummer stehen, weil ein Umlauf keine durchgehende Kette sein muss: Die
Zuordnung wird bewahrt und nicht geraten. Das Entfernen lässt die Kette stehen, weil sie die Aussage
über das Fahrzeug ist und der Kurs nur ihr Etikett. Wer beides will, führt beides aus.

Zwei Folgen, die sichtbar gemacht werden müssen: Das Entfernen wirkt über die ganze Kette — vier
markierte Spalten können zwölf Fahrten treffen, und der Bedienknopf trägt deshalb die Zahl der
Fahrten, nicht der Spalten. Und bleibt ein Kurs danach ohne jede Fahrt, ist seine Nummer zwar frei,
die leere Hülle bleibt stehen und erscheint in der Kurs-Übersicht unter „Leere Umläufe".
Gelöscht wird sie **nicht** von selbst — das bleibt eine ausdrückliche Entscheidung, dort per Knopf.

Betriebshof-Fahrten bleiben beim Auflösen stehen, solange man sie nicht ausdrücklich einschließt:
„Verbindungen auflösen" meint die Anschlüsse, und eine Betriebsfahrt ist eine eigenständige Aussage,
die nicht nebenbei verschwinden soll. Wer eine einzelne wieder loswerden will, löst sie im Board
direkt an der Fahrt — die Marke trägt dafür ein „Lösen" wie jeder Anschluss auch. Eine Entscheidung,
die sich setzen lässt, muss sich auch zurücknehmen lassen; sonst bliebe ein Fehlgriff für immer
stehen.

### K10 — Ein Durchlauf ist ein Anschluss mit eigener Gewissheit

**Entschieden und umgesetzt 05.10.2026 (ROADMAP I-16).** An einem Tauschpunkt (K7) verlässt
das Fahrzeug den Halt nicht, nur die Liniennummer wechselt: Am City Carré wird aus der 1 die 5. Das
ist eine andere Aussage als ein Anschluss an einer Wendestelle, und zwar nicht in der Physik, sondern
in der **Gewissheit**:

| | Wende | Durchlauf |
|---|---|---|
| Fahrzeug fährt weiter | laut Pflege | laut Pflege |
| Woher der Anschluss kommt | rekonstruiert aus Wendezeit und Fahrplanlogik | fast zwingend — der Fahrgast bleibt sitzen |
| Sichtung davor sagt etwas über danach | nein | ja, als abgeleitete Aussage |

**Ein Merkmal am Anschluss, keine neue Art.** `trip_links.through_run` (boolean, Vorgabe `false`),
nur bei `kind = link`. Start und Ende bleiben, was sie sind; ein Durchlauf ist ein Anschluss.

**Gesetzt, nicht berechnet** — aus demselben Grund wie der Tauschpunkt-Schalter selbst: Halt-Gleichheit
allein trennt nicht, eine Wendeschleife mit nur einem Halt sieht genauso aus.

- Der **Mengen-Lauf** setzt das Merkmal, wenn der Haken *Tauschpunkt* gesetzt ist. Der Haken stellt
  zugleich die Mindestwende auf 0 — am Tauschpunkt liegen Ankunft und Abfahrt oft auf derselben
  Minute; ohne Haken gilt wieder der vorige Wert.
- Beim **Einzelklick** wählt ein Schalter über dem Board, als was der nächste Anschluss entsteht:
  **Wende** (Vorgabe) oder **Durchlauf**. Er gilt für jeden weiteren Klick an dieser Haltestelle und
  springt beim Haltestellenwechsel auf Wende zurück. Statt einer Checkbox je Anschluss, wie
  ursprünglich geplant — an einem Tauschpunkt hieße das, jeden Anschluss einzeln umzustellen.
- **Nachträglich** schaltet ein Chip **Wende ⇄ Durchlauf** am angelegten Anschluss um, ohne den
  Anschluss und damit die Kursnummer anzufassen.
- **Bestand:** Die vor K10 angelegten Anschlüsse am City Carré und an der Listemannstraße tragen das
  Merkmal nicht. `php artisan trip-links:mark-through-runs <Haltestelle> [--apply]` holt es je
  Haltestelle nach — ohne `--apply` nur Vorschau, nach demselben Halt-Kriterium.

**Die Sichtung wirkt über den Durchlauf, nicht über die Wende.** Eine Sichtung an einer Fahrt färbt die
über Durchläufe verbundenen Fahrten in einer **eigenen, schwächeren Stufe** („über Durchlauf
bestätigt", `seen_through`, hellgrün mit Rand), nicht grün. Sie geht in beide Richtungen, nur von
bestätigten oder angenommenen Sichtungen aus, und nur mit derselben Nummer; eine eigene Markierung
der Fahrt (`seen`, `disputed`) geht vor. Die Weitergabe endet an der ersten Wende. Schwächer deshalb, weil auch ein
Durchlauf brechen kann — Störung, Fahrzeugtausch.

**Was K10 nicht berührt:**

- Den **Matching-Algorithmus** (SPEC §3.2/§3.3): Eine Sichtung gehört weiter zu genau einer Fahrt. Die
  Weitergabe ist eine abgeleitete Anzeige, keine zweite Zuordnung.
- Die **Kursauskunft** (Fluss 2): bewusst in einem ersten Schritt nicht — sie ist der Vertrag mit dem
  Tracker. Ob sie den Durchlauf nutzt, ist eine eigene Entscheidung.

---

## 3. Datenmodell

```
schedule_periods ─┐
                  ├─ line_versions ── consolidated_trips ─┬─ trip_links (Kette)
                  │                                       └─ course_trips ── courses
                  └─ courses

stop_groups (Haltestelle) ── stop_group_members ── consolidated_stops (Halt)
                  └─ depots (Betriebshof) ── trip_links.depot_id
```

### 3.1 Die Haltestelle über dem Halt

**`stop_groups`** — der Betriebspunkt (K6).

| Spalte | Typ | Anmerkung |
|---|---|---|
| `name` | varchar | Anzeigename, editierbar |
| `name_key` | varchar NULL | Schlüssel der Automatik; `NULL` bei einer von Hand angelegten Gruppe — die sammelt nichts automatisch ein |
| `created_via` | varchar(8) | `auto` \| `manual` |
| `note` | varchar NULL | |

**`stop_group_members`** — `stop_group_id`, `consolidated_stop_id` (**unique**: ein Halt gehört
zu genau einer Haltestelle), `assigned_via` (`auto` \| `manual`).

`assigned_via = manual` ist keine Herkunftsnotiz, sondern eine **Sperre**: Der Namensabgleich
fasst solche Zeilen nicht an.

Die Automatik läuft beim Import-Abschluss (nach der Halt-Konsolidierung) und ist idempotent —
sie ordnet nur zu, was noch keiner Haltestelle angehört.

**`trip_links`** — eine Zeile ist **eine Entscheidung** und entspricht genau einer Zeile im Editor.

| Spalte | Typ | Anmerkung |
|---|---|---|
| `from_trip_id` | bigint NULL → `consolidated_trips` | indiziert; **kein** Unique mehr, siehe unten |
| `to_trip_id` | bigint NULL → `consolidated_trips` | indiziert; **kein** Unique mehr, siehe unten |
| `stop_id` | bigint → `consolidated_stops` | wo der Übergang stattfindet |
| `kind` | varchar(8) | `link` \| `start` \| `end` |
| `depot_id` | bigint NULL → `depots` | nur bei `start`/`end`, und auch dort **freiwillig** (§3.2) |
| `note` | varchar NULL | z. B. „über Schleswiger Straße" |

- `kind=link` — beide gesetzt: A endet, B beginnt.
- `kind=start` — nur `to_trip_id`: Ausrücken.
- `kind=end` — nur `from_trip_id`: Einrücken.

`kind` ist aus den NULL-Spalten ableitbar und wird trotzdem gespeichert: Es macht Abfragen und
Absicht lesbar.

#### Die Fachregel gilt je Tag, nicht je Fahrt

**Entschieden 23.09.2026.** Bis dahin trugen `from_trip_id` und `to_trip_id` je einen
Unique-Constraint: Ein Fahrzeug hat höchstens einen Nachfolger und höchstens einen Vorgänger.
Das stimmt **an einem Tag** — aber eine Fahrt lebt über viele Tage, und die fallen in
verschiedene Versionsstände.

Der Fall, an dem es aufbrach: Am City Carré wechselt die 13 mitten in der Periode die Version,
die 1, 2 und 5 nicht.

```
Fahrt 27886   Linie 2 v1   gültig 21.09. – 15.10.   kommt 04:42 an
  └ verknüpft mit 13 v1 (gültig 21.09. – 09.10.)

→ an den Tagen 12.10. – 15.10. hat sie keinen Nachfolger
→ real fährt dasselbe Fahrzeug weiter, auf die 13 der neuen Version
→ die stand offen daneben und ließ sich nicht verknüpfen
```

Die Constraints sind deshalb gefallen. An ihre Stelle tritt eine Überschneidungsprüfung
({@see TripLinkValidity}): **Zwei Anschlüsse an derselben Fahrt sind erlaubt, solange sie sich
an keinem Tag berühren.** Die Regel gilt unverändert, nur je Tag.

Die Gültigkeit eines Anschlusses ist der **Schnitt** der Intervalle beider Linien-Versionen —
das Fahrzeug kann nur weiterfahren, wenn beide Fahrten an diesem Tag stattfinden. Bei einer
Betriebsfahrt (`start`/`end`) sind es die Tage der einen beteiligten Fahrt; sie belegt ihre
Seite genauso, denn das Fahrzeug fährt nicht zugleich in den Hof und weiter.

**Gerechnet wird in Betriebstagen.** `line_version_intervals` steht bereits darin: Eine
N1-Fahrt um 01:45 läuft kalendarisch am Samstag, ihr Intervall nennt den Freitag, weil die
Betriebstag-Grenze der Nachtlinien bei 12:00 liegt (FAHRPLANPERIODEN §10). Für einen Anschluss
vom Tag- aufs Nachtnetz ist das wesentlich: Beide Seiten tragen denselben Betriebstag, und nur
deshalb ist ihr Schnitt aussagekräftig. Kalendarisch gerechnet läge jeder solche Anschluss um
einen Tag daneben.

**Gerechnet wird auf den Tagen, an denen der Fahrplantyp gilt — nicht auf der Spanne.**
`line_version_intervals` trägt Zeiträume: Eine `mo_fr`-Version vom 21.09. bis 15.10. schließt
vier Wochenenden ein, an denen sie nicht gilt. Ohne diesen Schnitt meldete die Deckungsrechnung
ausgerechnet dort eine Lücke, wo die Pflege vollständig ist — grenzen zwei Versionen einer
Nachbarlinie am Freitag und am Montag aneinander, sähe der Samstag dazwischen aus wie ein Tag
ohne Nachfolger. Dieselbe Beschneidung wie beim Versionsstand, und aus demselben Grund.

**Warum die Datenbank das nicht selbst erzwingt:** Die Gültigkeit hängt an
`line_version_intervals`, und die ändern sich mit jedem Import. Ein Ausschluss-Constraint
darüber bräche beim nächsten Feed.

Am Bestand gemessen (875 Anschlüsse): 8 ließen die endende Fahrt an manchen Tagen ohne
Nachfolger, 4 die beginnende ohne Vorgänger. Zwei Haltestellen betroffen — aber **83**
Linie/Typ/Perioden-Kombinationen haben mehr als eine Version, und genau dort entsteht der Fall,
sobald zwei benachbarte Linien zu verschiedenen Zeitpunkten wechseln.

### 3.2 Der Betriebshof

**Entschieden 22.09.2026.** Magdeburg hat drei Betriebshöfe, und sie sind nach Verkehrsmittel
getrennt:

| Hof | Nimmt auf | Haltestellen |
|---|---|---|
| **Nord** | Tram | `Betriebshof Nord / AMROC` |
| **Westerhüsen** | Tram | `Westerhüsen (Betriebshof)`, `Schleswiger Straße` |
| **Kroatenwuhne** | Bus | *keine* |

Eine Kette, die bewusst ohne Anschluss beginnt oder endet, fährt aus einem von ihnen aus oder in
einen von ihnen ein — und *welcher* das ist, ist eine Auskunft, die die Marke allein nicht gibt.

Kroatenwuhne ist zugleich der Beleg dafür, dass `depots` eine eigene Tabelle sein muss: Der Hof
ist **keiner Haltestelle zugeordnet**. Als Haken an einer `stop_group` ließe er sich gar nicht
führen.

**`depots`**

| Spalte | Typ | Anmerkung |
|---|---|---|
| `name` | varchar(120) | **unique** — „Nord" zweimal wäre an der Fahrt nicht auseinanderzuhalten |
| `short_name` | varchar(16) NULL | Kurzform für enge Stellen; fehlt sie, trägt die Anzeige den vollen Namen |
| `modes` | json NULL | leer = **alle** Verkehrsmittel; sonst `tram`/`bus` |
| `active` | boolean | stillgelegt = aus der Auswahl, an alten Entscheidungen lesbar |
| `note` | varchar NULL | |

**`depot_stop_groups`** — `depot_id`, `stop_group_id`, unique auf beide zusammen.

**Mehrere Haltestellen je Hof, und das ist der Regelfall.** Die Westerhüsener Ausrückfahrten
beginnen fast immer an der **Schleswiger Straße**, nicht am Hof selbst: Der Weg dorthin ist eine
Betriebsfahrt, die im Fahrplan gar nicht steht. Eine einzelne `stop_group_id` am Hof hätte genau
den Normalfall verfehlt.

Bewusst **kein** Unique auf `stop_group_id` allein: An einer Haltestelle können ein Tram- und ein
Bushof hängen.

#### Die Zuordnung setzt den Hof von selbst

Wer an einer zugeordneten Haltestelle eine Fahrt als Betriebsfahrt markiert, bekommt den Hof
gleich mitgesetzt. Das ist keine Bequemlichkeit, sondern folgt aus der Zuordnung: Wer an der
Schleswiger Straße ausrücken lässt, meint Westerhüsen.

**Geraten wird dabei nicht.** Der Hof bleibt offen, wenn

- keiner an dieser Haltestelle hängt,
- keiner das Verkehrsmittel der Fahrt aufnimmt,
- der passende stillgelegt ist,
- **oder mehrere passen.**

Der letzte Fall ist der wichtigste: Eine offene Angabe ist als „noch offen" lesbar und lädt zur
Pflege ein; ein zufällig gewählter Hof steht als Tatsache in den Daten und fällt niemandem auf.

Ein ausdrückliches `depot_id: null` beim Anlegen heißt „bewusst offen" und unterdrückt die
Automatik. Fehlt das Feld ganz — der übliche Weg aus dem Board —, greift sie.

**Der Hof hängt an der Entscheidung, nicht am Kurs.** Das ist die eigentliche Festlegung hier:
Aus- und Einrückhof sind **nicht zwangsläufig derselbe**. Ein Fahrzeug rückt morgens aus Nord aus
und abends in Westerhüsen ein, wenn der Umlauf es dorthin trägt. Ein Feld am Kurs könnte das nicht
ausdrücken; zwei Felder am Kurs wären eine Verdopplung der Marken, die es schon gibt.

**Die Angabe ist freiwillig.** Beginnt eine Kette an einer Endstelle, steht der Hof oft nicht fest
— ein erzwungener Wert wäre dort geraten, und Geratenes ist schlimmer als eine offene Angabe.
Daraus folgen drei Zustände, die auseinanderzuhalten sind:

| Zustand | Bedeutung |
|---|---|
| keine Marke | Der Umlauf beginnt oder endet ins Leere — **das ist die Lücke** |
| Marke ohne Hof | Die Betriebsfahrt ist festgehalten, der Hof ist offen — gültiger Endzustand |
| Marke mit Hof | vollständig |

Fielen die ersten beiden zusammen, wäre eine gepflegte Betriebsfahrt von einem Pflegerückstand
nicht zu unterscheiden — derselbe Grund, aus dem `start`/`end` überhaupt von „noch nicht gepflegt"
getrennt sind (§1).

**Warum eine eigene Tabelle und kein Haken an der Haltestelle.** Kroatenwuhne liegt an keiner —
als Haken an einer `stop_group` ließe er sich gar nicht führen. Dazu kommt, dass die
`stop_groups` beim Import über den Namen neu gebildet werden, ein Betriebshof aber gepflegtes
Wissen ist und das überstehen soll. Und ein Hof kann mehrere Haltestellen haben, eine Haltestelle
mehrere Höfe — das ist eine Beziehung, kein Feld.

**Gelöscht wird nur, was niemand benutzt.** Hängt eine Entscheidung daran, antwortet der Endpunkt
mit 409 und verweist aufs Stilllegen: Die Angabe „ausgerückt aus Nord" soll nicht verschwinden,
nur weil der Hof heute nicht mehr betrieben wird.

**Der Hof geht beim Versionswechsel mit** (K4): Ein Fahrplanwechsel ändert nicht, aus welchem Hof
ein Umlauf ausrückt.

**`courses`** — `period_id`, `day_type`, `number`, `note`. Index auf
`(period_id, day_type, number)`, bewusst **kein** Unique (K3).

**`course_trips`** — `course_id`, `consolidated_trip_id` (**unique**: eine Fahrt gehört zu
höchstens einem Umlauf). Die Zuweisung erfolgt immer für die **ganze Kette**, nie für eine einzelne
Fahrt.

Vergeben wird über die **Nummer**, nicht über eine ID: Wer sie am Fahrzeug abliest, tippt sie ein,
und ein im Strang noch unbekannter Umlauf entsteht dabei. Dieselbe Nummer zweimal zu setzen hängt
die zweite Kette an den bestehenden Umlauf, statt einen zweiten anzulegen.

**Ein Anschluss überträgt den Kurs von selbst.** Wer zwei Fahrten verknüpft, sagt damit: dasselbe
Fahrzeug. Dann kann es nur eine Kursnummer geben — trägt eine Seite bereits eine, gilt sie ab
diesem Moment für die ganze zusammengewachsene Kette. Das von Hand nachzutragen wäre Arbeit, die
aus der Verknüpfung schon folgt.

Tragen **beide** Seiten einen Kurs, und zwar mit verschiedenen Nummern, wird nichts
überschrieben: Welcher der richtige ist, weiß nur der Pflegende. Der Widerspruch erscheint als
Warnung `course_conflict`, die Verknüpfung selbst bleibt bestehen — sie ist eine Aussage über das
Fahrzeug, der Kurs nur sein Etikett.

**Gleiche Nummer auf beiden Seiten wird zusammengeführt** (entschieden 05.10.2026). Das ist kein
Widerspruch, sondern derselbe Umlauf, der zweimal angelegt wurde: Zwei Teilstücke bekamen ihre
Nummer, bevor sie verknüpft waren, und weil sich ihre Linien da noch nicht berührten, legte das
linienbezogene Nachschlagen (K3) je einen Kurs an. Anlass war Kurs „3" auf 1/2/5/13: Umlauf 40 und
47 hingen eine Woche lang an derselben Kette, jede Verknüpfung meldete nur `course_conflict`.
Zusammengeführt wird in den ältesten Kurs (kleinste ID), der andere wird gelöscht und im Feld
`course_merged` gemeldet; führende Nullen zählen dabei nicht.

Für Altfälle nennt die Kurs-Übersicht an einer Dublette den Zwilling und bietet „Hierher
zusammenführen" (`POST /api/v1/admin/courses/{course}/merge`). Und eine Lücke, an der die Vorfahrt
per Anschluss in einen **anderen** Umlauf weiterfährt, heißt dort nicht mehr „kein Anschluss",
sondern nennt diesen Umlauf (`previous_continues_in`) — sie war es, die den Fall verschleiert hatte.

### Warum an `consolidated_trips.id`

Die naheliegende Alternative wäre die Fahrt-**Signatur**, weil sie Importe überlebt. Sie scheidet
aus: Sie ist je Version **nicht eindeutig** — im Realbestand tragen 494 Signatur/Typ-Paare mehrere
Fahrten (dieselbe Linie fährt dieselbe Zeitsequenz unter verschiedenen Service-Mustern).

Die ID trägt dagegen: `TripConsolidationService::fillVersion()` schreibt eine Version nur, solange
sie unvollständig ist, und steigt sonst aus. Eine fertig konsolidierte Version wird nie neu
geschrieben, ihre Fahrt-IDs bleiben stabil. Der Restfall — eine Version, deren Konsolidierung
abbrach — betrifft nur Versionen, an denen noch niemand gepflegt haben kann; `cascadeOnDelete`
räumt dort korrekt auf.

---

## 4. Regeln für einen Anschluss

**Abgewiesen (422):**
- verschiedene Perioden oder verschiedene Fahrplantypen
- die **Haltestelle** passt nicht: `from.last_stop_id` und `to.first_stop_id` müssen derselben
  `stop_group` angehören. Geprüft wird die Haltestelle, nicht der Halt — sonst wäre an über der
  Hälfte aller Fahrt-Endpunkte kein Anschluss möglich (K6)
- die Gültigkeits-Intervalle beider Versionen überschneiden sich an keinem Tag — der Anschluss
  könnte nie zustande kommen
- **Gattungswechsel**: Ein Fahrzeug wird nie vom Tram zum Bus. Der *Linien*wechsel ist dagegen
  erlaubt und der Normalfall — beides auseinanderzuhalten ist wesentlich, weil dieselbe Linie
  beides sein kann (N2 liegt zeitweise als Tram und als Bus vor, Schienenersatzverkehr)
- Selbstverknüpfung oder Zyklus
- negative Wendezeit

**Abgewiesen (409):** eine der beiden Fahrten trägt bereits eine Entscheidung.

**Nur Hinweis, kein Fehler:**
- kurze Wendezeit (Schwelle `COURSE_MIN_TURNAROUND_MINUTES`, Vorgabe 3 Minuten)
- Linienwechsel — ausdrücklich erlaubt (K1)

**Die Wendezeit wird entlang des Betriebstags gerechnet, nicht nach der Uhr.** Das ist keine
Feinheit: Der gtfs.de-Feed notiert **keine** Zeiten jenseits 24:00, eine Nachtfahrt um Viertel nach
zwölf steht dort als `00:19:00`. Nach der Uhr gerechnet wäre die Wendezeit von `23:20` auf `00:19`
negativ — **jeder** Nachtlinien-Anschluss über Mitternacht wäre abgewiesen worden. Maßgeblich ist
der Sortierschlüssel aus dem `OperatingDayResolver` (FAHRPLANPERIODEN §10); jede Seite trägt dabei
die Grenze ihrer eigenen Linie.

Nie lexikalisch vergleichen: Die GTFS-Spezifikation erlaubt `7:00:00` neben `07:00:00`, und als
String ist `"7:00:00" > "23:50:00"`.

### 4.1 Im Mengen-Lauf gelten dieselben Regeln — mit anderer Folge

Die Zulässigkeitsprüfung liegt im `TripLinkRuleService` und wird von beiden Wegen benutzt. Sie
**wirft nie**, sondern antwortet mit einem Grund; erst der Aufrufer entscheidet, was daraus wird:

| | Einzelklick | Mengen-Lauf |
|---|---|---|
| Regelverstoß | 422, nichts geschieht | Zeile übersprungen, Grund gemeldet, Lauf läuft weiter |
| Fahrt schon entschieden | 409 | Zeile übersprungen (`trip_decided`) |
| Kurs-Widerspruch | Warnung, Anschluss bleibt | Warnung, Anschluss bleibt, gezählt in `course_conflicts` |
| Gleiche Nummer auf beiden Seiten | zusammengeführt, `course_merged` | zusammengeführt, gezählt in `courses_merged` |

Ein einzelner Zwischenfall darf einen Lauf über vierzig Übergänge nicht abbrechen. Gedoppelte
Regeln liefen dagegen auseinander — und dann verknüpfte der Lauf, was der Einzelklick abweist.

**Nie überschreiben, in beide Richtungen.** Was bereits eine Entscheidung oder eine Kursnummer
trägt, wird übersprungen und gemeldet. Ein zweiter Lauf ist damit folgenlos. Wer etwas ändern will,
löst oder entfernt es erst — dafür gibt es K9.

---

## 5. Offene Punkte

- **Nachtlinien-Betriebstag** — FAHRPLANPERIODEN §8: N1 fährt montags anders als Di–Fr, weil die
  Nacht von Sonntag auf Montag eine Sonntagsnacht ist. Der `mo_fr`-Strang fasst für Nachtlinien
  zwei Fahrpläne zusammen; der Editor erbt diese Unschärfe.
- **Zufluss aus Sichtungen** (I-04/I-05) — wie eine beobachtete Kursnummer auf eine gepflegte Kette
  trifft und was bei Widerspruch gilt, ist noch nicht festgelegt. Ein erster Baustein steht mit K10:
  Über einen Durchlauf wirkt eine Sichtung als abgeleitete Aussage weiter, über eine Wende nicht.
- **Umläufe über Mitternacht hinaus** — eine Kette, die um 25:30 endet, gehört zum Betriebstag des
  Vortags. Das Modell trägt es (GTFS-Wallclock bleibt erhalten); ob die Anzeige es deutlich genug
  macht, zeigt die Pflege.

---

## 6. Bezug

- ROADMAP **I-14** (Pflege je Übergang), **I-15** (Mengen-Läufe, K7–K9); schließt I-13 (D)
  „Kurs je Fahrt anzeigen".
- Versionen und Perioden: [`FAHRPLANPERIODEN.md`](FAHRPLANPERIODEN.md) §4, §5.4, §6.
- Sichtungs-Anbindung: [`INTEGRATION_MDKURSTRACKER.md`](INTEGRATION_MDKURSTRACKER.md) §4,
  [`MDKURSTRACKER_REQUIREMENTS.md`](MDKURSTRACKER_REQUIREMENTS.md) (Annahme E2 durch K3 korrigiert).
