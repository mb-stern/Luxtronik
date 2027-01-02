# Abgleich des WebSocket-Berichts vom 25.10.2026

Basis: 104 Einträge auf zehn Informationsseiten, Software V3.86.1 (r7762).
Die erste Tabelle dokumentiert den Stand vor der gezielten Ergänzung. Die Zahlen
gelten für diesen Bericht, nicht für alle Luxtronik-Modelle. Ein Eintrag ist nicht immer genau eine Symcon-Variable:
Ein Fehlereintrag enthält beispielsweise Zeitstempel und Fehlercode.

| Kategorie | Berichtseinträge | Vorhandene bzw. zusätzliche Idents |
| --- | ---: | ---: |
| Bereits korrekt automatisch zugeordnet | 65 | 65 vorhandene |
| Zusätzlich eindeutig vorhandenen Idents zuordenbar | 13 | 18 vorhandene |
| Klar benannte Zusatzfelder ohne passenden bisherigen Ident | 14 | 14 zusätzliche bei Übernahme |
| Zuordnung zu bestehenden Idents noch zu prüfen | 12 | Noch offen |
| Gesamt | 104 | Keine 1:1-Zählung von Einträgen und Idents |

Damit sind 78 Einträge auf 83 bestehende Idents abbildbar. Darin enthalten sind
die fünf bereits eingeführten WebSocket-Idents für EEV Heizen/Kühlen, Ventil BOSUP
und AO 21/22. Die 14 zusätzlichen Idents sind inzwischen als 400006–400019
unten in der Checkboxliste auswählbar. Bestehende Idents bleiben unverändert.

Mit den bestätigten Beschriftungen der sechs Betriebsstundenzähler sind damit
85 der 104 Berichtseinträge technisch zugeordnet. Zyklisch werden davon nur
benötigte fehlende Werte übernommen. Der spätere Abgleich mit V3.92.3 ist unten dokumentiert. Die vollständige Diagnose liest weiterhin alle Seiten. Inzwischen sind auch die fünf
Fehlereinträge mit den bestehenden Zeitstempeln und Codes sowie der Sammel-ID 400020
umgesetzt. Die tägliche Bestandsabfrage und die Konfigurationsdiagnose ermitteln
die verfügbaren Seiten unabhängig von ausgewählten Messobjekten.

Die 13 zusätzlich zuordenbaren Einträge sind sechs Betriebsstundenzähler,
Bivalenzstufe, fünf Fehlereinträge (je Zeitstempel und Code) und Betriebszustand.
Der Betriebszustand ist im Bericht leer: Sein Ident ist eindeutig, ein aktueller
Zustandswert lässt sich aus der leeren Zeichenfolge nicht gewinnen. Fehlercodes
und Reihenfolge werden durch den älteren Java-3004-Bericht bestätigt; Zeitstempel
benötigen die Gerätezeitzone.

Die 14 Zusatzfelder sind die Restzeiten Freigabe ZWE und Freigabe Kühlung,
Laufzeit Ø VD1, der vollständige Softwarestand einschließlich Revision,
HZ/IO, ASB, ASB HW Revision, Inverter SW Version, Abtaubedarf, letzte Abtauung,
Wärmemenge Zusatzwärmeerzeuger, Wärmemenge seit angegebenem Datum, Wärmemenge
seit Reset und GLT-Art. Die Kühlfreigabe-Restzeit ist kein Ersatz für den
bestehenden booleschen Ident `Freigabe_Kuehlung`.

## Abgleich mit V3.92.3 am 02.01.2027

Die Gegenprobe mit Java 3004 und den WebSocket-Informationsseiten ergab folgende Zuordnungen.

| Modul-ID | WebSocket | Prüfung |
|---|---|---|
| 79 | Anlagenstatus → Bivalenz Stufe | Beide Schnittstellen meldeten Stufe 1. Gültige Stufen sind 1 bis 3. |
| 111–115 | Abschaltungen → Zeitpunkte | Alle fünf Zeitpunkte stimmten sekundengenau überein. Der neueste Eintrag entspricht ID 115, der älteste ID 111. |
| 244 | Temperaturen → Vorlauf max. | Java 600 entspricht 60,0 °C über WebSocket und Modbus IR 10112. Nur der Java-Rohwert wird im Java-Konverter durch zehn geteilt. |
| 249 | Temperaturen → TFL1 | Flüssigkeitstemperatur vor EEV Heizen. Java 220, 219, 218 entsprachen 22,0, 21,9 und 21,8 °C. |
| 250 | Temperaturen → TFL2 | Flüssigkeitstemperatur vor EEV Kühlen. Java 313, 312, 311 entsprachen 31,3, 31,2 und 31,1 °C. |

Bei den Abschaltungen werden nur fünf gültige, streng absteigend sortierte
Zeitpunkte übernommen. Die Modulkonfiguration bestimmt die Zeitzone.
Der beobachtete Grund war bei allen fünf Einträgen derselbe. Eine allgemeine
Codeübersetzung für IDs 106–110 ist damit nicht belegt. Die Kachel verwendet
weiterhin die zusammengehörigen Java-Zeiten und -Gründe. Für die zweite
Gruppe von Zeitstempeln (222–226) ist keine Zuordnung bestätigt.

Neu angelegte Variablen für 244, 249 und 250 sind Gleitkommazahlen mit Temperaturdarstellung.
Vorhandene Textvariablen behalten Typ, Namen, Ident und Objekt-ID und bekommen den
korrigierten Zahlenwert als Text. Archivierte Werte werden nicht umgerechnet.
Nur neue Variablen für 249 und 250 bekommen die Idents
`Fluessigkeitstemperatur_vor_EEV_Heizen` und `Fluessigkeitstemperatur_vor_EEV_Kuehlen`.
Das Modul aktualisiert bestehende `unbekannt_249` und `unbekannt_250` weiterhin direkt.

Im Heizbetrieb stimmten die Werte unter **Anlagenstatus** in vier Messungen
mit Java auf 0,01 kW überein. „Heizleistung Ist“ (257) lag bei 2,52 bis 2,56 kW.
„Leistungsaufnahme“ (268) lag bei 0,61 kW und wird als 610 W übernommen.
Java lieferte zum Vergleich 608 bis 611 W. Der gleichnamige Menüpunkt
**Leistungsaufnahme** enthält dagegen Energiezähler in kWh.

V3.92.3 liefert HZ/IO- und ASB-Revision, ASB-Hardwareversion und Inverter-Software
(400010–400013) teilweise in HTML-Zeilen. Separate Textfelder haben Vorrang.

Bei ID 154 blieb Java auch unter Last bei null. Für diesen Gesamtwärmezähler
verwendet das Modul den ersten positiven Wert in der eingestellten Quellenreihenfolge.
Fehlt er, bleibt der letzte Stand erhalten. Auch ein neuer Zähler wird deshalb
erst mit seinem ersten positiven Wert veröffentlicht. Die gespeicherte Präferenz
bleibt erhalten.

AIn 21/22, die beiden Wärmepumpentyp-Felder und der leere Betriebszustand
bleiben offen. Abweichungen bei 151, 154 und 189 sind kein Beleg für eine
andere Skalierung.

Die [Java-3004-Tabelle](https://github.com/strahl/Home-Assistant-Luxtronik/blob/master/3004.md)
und [Bounis Protokollbeschreibung](https://github.com/Bouni/Luxtronik-2/blob/master/documentation.md)
sind ergänzende Community-Quellen. Die WebSocket-Zuordnung beruht auf dem
Vergleich mit den Reglerdaten.

## Schreibbefehle

Der Bericht enthält ausschließlich Informationen, keine Einstellparameter mit
Schreiboptionen, Rohwerten, Grenzen und Schrittweiten. Er bestätigt deshalb null
direkte WebSocket-Parameteraktionen; die Anzahl zusätzlich benötigter Schreib-Idents
ist noch nicht bestimmbar. WebSocket ergänzt Messwerte automatisch; Java/Modbus bestimmen den Schreibweg.

Der vorhandene Katalog umfasst sieben Java-Hauptbedienwerte und 160 konkret in der
Konfiguration angebotene Zeitprogrammfelder, zusammen 167 Java-Schreib-Idents.
Die allgemein validierte Parameter-Spanne 223–505 bedeutet nicht, dass alle 283
Nummern als Zeitprogrammfelder angeboten werden. Modbus bietet 41 Schreibfunktionen,
drei davon mit bereits gemeinsam genutzten Sollwert-Idents. Das ergibt 205
unterschiedliche vorhandene Schreib-Idents über beide Protokolle.

Welche dieser Idents über WebSocket schreibbar sind und welche zusätzlichen
Schreibfelder angeboten werden, muss ein gesonderter lesender Test der Seiten
„Einstellungen“ und „Zeitschaltprogramm“ samt Metadaten ermitteln. Das ist von
einem tatsächlichen Schreibtest mit Rücklesen zu unterscheiden. Die bestehende
LUX-Display-Fernbedienung über WebSocket ist keine direkte Parameterzuordnung.
