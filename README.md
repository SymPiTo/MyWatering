# Bewässerungssteuerung (`Bewaesserung`) – IP-Symcon Modul

Ein intelligentes IP-Symcon-Modul (`IPSModule`) zur manuellen und automatischen Steuerung von bis zu **drei Bewässerungsventilen (Beeten)** aus einer Regentonne. Das Modul berücksichtigt Füllstand, Bodenfeuchte, lokale Außensensoren, aktuelle Wetterdaten sowie eine mehrtägige Wetterprognose und stellt eine eigene **HTML-Kachelvisualisierung (`module.html`)** bereit.

---

## Inhaltsverzeichnis

1. [Funktionsübersicht](#funktionsübersicht)
2. [Architektur & Datenfluss](#architektur--datenfluss)
3. [Konfigurationsparameter (Properties)](#konfigurationsparameter-properties)
4. [Instanzvariablen & Timer](#instanzvariablen--timer)
5. [Bewässerungslogik & Berechnungsregeln](#bewässerungslogik--berechnungsregeln)
6. [Sensor-Plausibilitätsprüfung & Sicherheitsmechanismen](#sensor-plausibilitätsprüfung--sicherheitsmechanismen)
7. [Schnittstelle zur HTML-Visualisierung (`module.html`)](#schnittstelle-zur-html-visualisierung-modulehtml)

---

## Funktionsübersicht

* **Bis zu 3 unabhängige Bewässerungskreise (Beete):** Individuelle Benennung, Ventilsteuerung, Verbrauchserfassung (Liter), Sollmengen-Vorgabe und optionale Bodenfeuchtemessung.
* **Regentonnen-Überwachung:** Berechnung der verfügbaren Wassermenge in Litern aus Füllstand (`%`) und Gesamtkapazität (`Liter`) sowie Überwachung der Wassertemperatur.
* **Zeitgesteuerte Automatik:** Konfigurierbare Startzeit mit einem **2-Stunden-Zeitfenster** und zyklischer Prüfung alle **15 Minuten** (`900 s`).
* **Dynamisches Gießintervall:** Automatische Verkürzung (`-1 Tag`) bei Hitzeperioden oder Verlängerung (`+1 Tag`) bei kühler Witterung.
* **Wetter- & Sensor-basierte Mengenberechnung (Faktor `0.0` bis `1.5`):**
  * **Priorisierung der Messwerte:** Lokale Außensensoren $\rightarrow$ Stündliche aktuelle Wetterdaten $\rightarrow$ Tages-/Wochenprognose.
  * **Schutzsperren:** Automatischer Stopp bei ausreichender Bodenfeuchte, Frostgefahr, Kälte, Schneefall oder akutem Niederschlag.
  * **Vorausschauende Dämpfung:** Reduziert die Wassermenge um 50 %, wenn für den Folgetag kräftiger Regen angekündigt ist.
* **Automatische Abschaltung & Flankenerkennung:** Schließt Ventile selbstständig, sobald der gemessene Verbrauch die Sollmenge erreicht, und protokolliert beim Ausschalten automatisch den Zeitstempel *„Zuletzt bewässert“*.
* **Diagnose & Transparenz:** Speichert die letzte Automatik-Entscheidung inklusive Begründung im Objektbaum und in der Visualisierung.

---

## Architektur & Datenfluss

```
┌─────────────────────────────────────────────────────────────────────────┐
│                          Externe IP-Symcon Variablen                    │
│  • Regentonne (Füllstand %, Temperatur °C)                              │
│  • Lokale Außensensoren (Temperatur °C, Luftfeuchte %)                 │
│  • Wetterdaten (JSON: Aktuelles Wetter & Wochenprognose)                │
│  • Pro Beet (1..3): Ventil, Verbrauch (l), Sollmenge (l), Bodenfeuchte  │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │ VM_UPDATE (MessageSink)
                                     ▼
┌─────────────────────────────────────────────────────────────────────────┐
│                         Bewaesserung (IPSModule)                        │
│                                                                         │
│  1. syncValveTransitionsAndTargets()                                    │
│     └─ Prüft Verbrauch >= Sollmenge -> Ventil schließen                 │
│     └─ Erkennt Ausschaltflanke -> setzt Valve{i}LastWatered             │
│                                                                         │
│  2. runAutomaticIrrigationIfDue() (bei aktiver Automatik)               │
│     └─ Prüft 2h-Zeitfenster ab Startzeit & effektives Gießintervall     │
│     └─ evaluateForecastWeek() -> berechnet Faktor (0.0 .. 1.5)          │
│     └─ Prüft Wasservorrat in Regentonne -> öffnet Ventil & setzt Soll   │
│                                                                         │
│  3. buildPayload() -> UpdateVisualizationValue()                        │
└────────────────────────────────────┬────────────────────────────────────┘
                                     │ JSON Payload
                                     ▼
┌─────────────────────────────────────────────────────────────────────────┐
│                    HTML-Kachelansicht (module.html)                     │
│  • Live-Anzeige von Tonne, Wetter, Beeten, Status & nächster Gießzeit   │
│  • Interaktive Steuerung via RequestAction()                            │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## Konfigurationsparameter (Properties)

### 1. Regentonne & Wetterdaten

| Property | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `LevelVariableID` | `int` | `0` | Variablen-ID des Füllstands der Regentonne in Prozent (`0–100 %`). |
| `TemperatureVariableID` | `int` | `0` | Variablen-ID der Wassertemperatur in der Regentonne (`°C`). |
| `CapacityLiters` | `int` | `200` | Gesamtes Fassungsvermögen der Regentonne in Litern (mind. `1`). |
| `WeatherForecastVariableID` | `int` | `0` | Variablen-ID einer JSON-Zeichenkette mit der mehrtägigen Wetterprognose (Index `0` = heute, Index `1` = morgen, usw.). |
| `CurrentWeatherVariableID` | `int` | `0` | Variablen-ID einer JSON-Zeichenkette mit den stündlich aktualisierten aktuellen Wetterdaten (Index `0`). |
| `OutdoorTemperatureVariableID` | `int` | `0` | Variablen-ID eines lokalen Außentemperatursensors (`°C`, höchste Priorität). |
| `OutdoorHumidityVariableID` | `int` | `0` | Variablen-ID eines lokalen Außenluftfeuchtesensors (`%`, höchste Priorität). |

### 2. Zeitsteuerung & Automatik

| Property | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `AutoIrrigationEnabled` | `bool` | `false` | Initialer Standardwert für die automatische Bewässerung. |
| `IrrigationStartHour` | `int` | `6` | Startstunde des täglichen Bewässerungsfensters (`0–23`). |
| `IrrigationStartMinute` | `int` | `30` | Startminute des täglichen Bewässerungsfensters (`0–59`). |
| `DynamicIntervalEnabled` | `bool` | `true` | Aktiviert die wetterabhängige Anpassung der Gießintervalle (`±1 Tag`). |

### 3. Schwellenwerte & Grenzwerte

| Property | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `MaxSoilMoisturePercent` | `float` | `55.0` | Maximale Bodenfeuchte (`%`). Wird dieser Wert erreicht oder überschritten, findet keine Bewässerung statt. |
| `FrostMinTempC` | `float` | `1.0` | Frostgrenze (`°C`). Bei aktueller Temperatur oder Tagesminimum $\le$ diesem Wert wird gesperrt. |
| `ColdMaxTempC` | `float` | `8.0` | Kältesperre (`°C`). Liegt die Tageshöchsttemperatur unter diesem Wert, wird nicht gegossen. |
| `HeatTempThresholdC` | `float` | `30.0` | Hitzeschwelle (`°C`) für erhöhte Wassermenge (`+0.25`) und Intervallverkürzung. |
| `CoolTempThresholdC` | `float` | `16.0` | Kühles-Wetter-Schwelle (`°C`) für reduzierte Wassermenge (`-0.20`) und Intervallverlängerung. |
| `HeatWeekDaysThreshold` | `int` | `3` | Anzahl der Hitzetage ($\ge 26\,^\circ\text{C}$) in der Wochenvorschau, ab der das Intervall verkürzt und der Faktor um `+0.10` erhöht wird. |
| `RainTodayStopMmHr` | `float` | `0.5` | Niederschlagsgrenze heute (`mm/h`). Ab diesem Wert wird die Bewässerung komplett gestoppt. |
| `RainTomorrowDampenMmHr` | `float` | `2.0` | Niederschlagsgrenze morgen (`mm/h`). Ab diesem Wert wird die heutige Wassermenge halbiert (`Faktor × 0.5`). |

### 4. Bewässerungskreise / Beete (`i = 1..3`)

| Property | Typ | Standard | Beschreibung |
| :--- | :--- | :--- | :--- |
| `Valve{i}Name` | `string` | `Beet {i}` | Anzeigename des Beetes (aktualisiert automatisch die Namen der Instanzvariablen). |
| `Valve{i}VariableID` | `int` | `0` | Variablen-ID des Schaltaktors/Ventils (`bool`). |
| `Valve{i}ConsumptionVariableID` | `int` | `0` | Variablen-ID des Durchfluss-/Verbrauchszählers (`Liter`). |
| `Valve{i}TargetVariableID` | `int` | `0` | Variablen-ID für die Soll-Wassermenge (`Liter`). |
| `Valve{i}MoistureVariableID` | `int` | `0` | Variablen-ID des Bodenfeuchtesensors (`%`). |

---

## Instanzvariablen & Timer

Beim Erstellen der Instanz legt das Modul automatisch folgende Statusvariablen und Timer an:

| Ident | Name | Typ / Profil | Steuerbar | Beschreibung |
| :--- | :--- | :--- | :---: | :--- |
| `AutoIrrigationActive` | `Automatik aktiv` | `Boolean` (`~Switch`) | Ja | Aktiviert/deaktiviert die automatische Bewässerung sowie den 15-Minuten-Timer. |
| `Valve{i}Interval` | `{Beetname} – Intervall (Tage)` | `Integer` | Ja | Basis-Gießintervall in Tagen (`0` = Automatik für dieses Beet deaktiviert, max. `365`). |
| `Valve{i}LastWatered` | `{Beetname} – Zuletzt bewässert` | `Integer` (`~UnixTimestamp`) | Nein | Zeitstempel des letzten Abschaltvorgangs (wird automatisch bei `Ein -> Aus` gesetzt). |
| `LastDecision` | `Letzte Automatik-Entscheidung` | `String` | Nein | Protokolliert Zeitstempel, Beet und Grund der letzten Automatik-Entscheidung. |

* **Timer `AutomationCheckTimer`:** Läuft bei aktiver Automatik alle **900 Sekunden (15 Minuten)** und ruft `RequestAction(..., 'CheckAutomation', 0)` auf.

---

## Bewässerungslogik & Berechnungsregeln

### 1. Ablauf der Automatikprüfung (`runAutomaticIrrigationIfDue`)
1. **Zeitfenster-Prüfung:** Bei regulärer Ausführung (`$ignoreWindow === false`) läuft die Automatik nur innerhalb von **2 Stunden (`7200 s`)** ab der konfigurierten Startzeit (`IrrigationStartHour:IrrigationStartMinute`). Beim manuellen Trigger `CheckAutomation` wird das Zeitfenster ignoriert.
2. **Vorratsermittlung:** Berechnet aus Füllstand (`%`) und Tonnenkapazität (`Liter`) das aktuell verfügbare Wasser.
3. **Prüfung je Beet (`1..3`):**
   * Überspringt unkonfigurierte oder bereits geöffnete Ventile.
   * Prüft, ob das Basisintervall $> 0$ ist und ob seit `Valve{i}LastWatered` das effektive Intervall (`effectiveIntervalDays * 86400 s`) verstrichen ist.
   * Berechnet über `evaluateForecastWeek()` den Wetter-/Bodenfaktor und multipliziert ihn mit der Basis-Sollmenge (`plannedLiters = round(baseTarget * factor, 1)`).
   * Prüft, ob genug Wasser in der Regentonne vorhanden ist (`availableLiters >= plannedLiters`).
   * Schreibt die berechnete Sollmenge in `Valve{i}TargetVariableID`, öffnet das Ventil und zieht die geplante Menge für nachfolgende Beete im selben Durchlauf vom verfügbaren Restbestand ab.

### 2. Dynamisches Intervall (`computeEffectiveIntervalDays`)
Wenn `DynamicIntervalEnabled` aktiv ist:
* **Verkürzung (`-1 Tag`, mindestens `1 Tag`):** Wenn die heutige Höchsttemperatur $\ge$ `HeatTempThresholdC` liegt **oder** die Anzahl der Hitzetage ($\ge 26\,^\circ\text{C}$) in der Wochenvorschau $\ge$ `HeatWeekDaysThreshold` ist.
* **Verlängerung (`+1 Tag`, maximal `30 Tage`):** Wenn die heutige Höchsttemperatur $<$ `CoolTempThresholdC` liegt.

### 3. Berechnung des Bewässerungsfaktors (`evaluateForecastWeek`)
Der Faktor startet bei **`1.0`** und wird auf den Bereich **`0.0` bis `1.5`** begrenzt:

* **Sofortiger Abbruch (`Faktor = 0.0`):**
  * Bodenfeuchte $\ge$ `MaxSoilMoisturePercent`
  * Aktuelle Temperatur oder Tagesminimum $\le$ `FrostMinTempC`
  * Tageshöchsttemperatur $<$ `ColdMaxTempC`
  * Aktueller Schneefall (erkannt über WMO-/Tomorrow.io-Codes `71–77`, `85–86`, `5000–5199` oder Text-Match *Schnee/Snow/Graupel*)
  * Aktueller oder heutiger Niederschlag $\ge$ `RainTodayStopMmHr`
* **Modifikatoren bei freigegebener Bewässerung:**
  * **Temperatur:** $\ge$ `HeatTempThresholdC` $\rightarrow$ **`+0.25`** | $\ge$ `max(CoolTemp, HeatTemp - 6)` $\rightarrow$ **`+0.15`** | $<$ `CoolTempThresholdC` $\rightarrow$ **`-0.20`**
  * **Luftfeuchte:** $\ge 85\,\%$ $\rightarrow$ **`-0.10`** | $< 45\,\%$ $\rightarrow$ **`+0.10`**
  * **UV-Index:** $\ge 6.0$ $\rightarrow$ **`+0.05`**
  * **Leichter Regen heute:** $> 0$ und $<$ `RainTodayStopMmHr` $\rightarrow$ **`-0.15`**
  * **Regen morgen:** $\ge$ `RainTomorrowDampenMmHr` (und Boden nicht extrem trocken) $\rightarrow$ **`× 0.5`**
  * **Wochen-Hitzetrend:** Hitzetage in der Woche $\ge$ `HeatWeekDaysThreshold` $\rightarrow$ **`+0.10`**

### 4. Ventilüberwachung & Flankenerkennung (`syncValveTransitionsAndTargets`)
Bei jedem `VM_UPDATE` und jedem Timer-Durchlauf:
* **Automatischer Stopp:** Ist ein Ventil geöffnet und erreicht der Verbrauchswert (`Valve{i}ConsumptionVariableID`) die Sollmenge (`Valve{i}TargetVariableID`), wird das Ventil automatisch geschlossen.
* **Zeitstempel-Speicherung:** Erkennt den Zustandswechsel eines Ventils von `true` auf `false` (`wasOpen && !$isOpen`) und speichert den aktuellen Unix-Timestamp in `Valve{i}LastWatered` – unabhängig davon, ob das Ventil manuell oder automatisch geschlossen wurde.

---

## Sensor-Plausibilitätsprüfung & Sicherheitsmechanismen

* **Bereichsprüfung (`getPlausibleSensorFloat`):**
  * **Temperaturwerte** (Tonne, Außensensor): Nur Werte zwischen **`-40.0 °C` und `+60.0 °C`** werden akzeptiert.
  * **Feuchtewerte** (Außenluftfeuchte, Bodenfeuchte): Nur Werte zwischen **`0.0 %` und `100.0 %`** werden akzeptiert.
  * Unplausible Ausreißer (z. B. Sensorfehler wie `85 °C` oder `-999`) werden verworfen (`null`) und als Warnung (`KL_WARNING`) im IP-Symcon-Meldungsfenster protokolliert.
* **Aktions-konformes Schreiben (`writeVariableValue`):** Prüft vor dem Setzen externer Variablen, ob eine `VariableCustomAction` oder `VariableAction` hinterlegt ist, und nutzt in diesem Fall `RequestAction()` statt `SetValue()`, damit Hardware-Aktoren (z. B. KNX, Homematic, Zigbee, Modbus) sauber schalten.
* **Fallback ohne Wetterdaten:** Sind keine Wetter- oder Sensordaten vorhanden, arbeitet das Modul sicher mit dem neutralen Faktor `1.0` weiter.

---

## Schnittstelle zur HTML-Visualisierung (`module.html`)

Das Modul aktiviert `SetVisualizationType(1)` und liefert über `GetVisualizationTile()` sowie `UpdateVisualizationValue()` ein JSON-Objekt an die JavaScript-Funktion `handleMessage(payload)` in `module.html`.

### Unterstützte `RequestAction`-Befehle aus der Kachel

| `$Ident` | `$Value` | Aktion |
| :--- | :--- | :--- |
| `autoIrrigation` | `bool` | Schaltet die Bewässerungsautomatik ein oder aus. |
| `Refresh` | `mixed` | Erzwingt eine sofortige Aktualisierung der Visualisierungsdaten. |
| `CheckAutomation` | `mixed` | Führt sofort eine vollständige Automatikprüfung außerhalb des 2h-Zeitfensters durch. |
| `valve1` .. `valve3` | `bool` | Öffnet oder schließt das jeweilige Ventil manuell. |
| `target1` .. `target3` | `float` | Ändert die Soll-Wassermenge (in Litern, auf 1 Nachkommastelle gerundet). |
| `interval1` .. `interval3` | `int` | Ändert das Gießintervall in Tagen (`0–365`). |

### Struktur des JSON-Payloads (`buildPayload`)

```json
{
  "levelPercent": 75.0,
  "liters": 150.0,
  "capacity": 200,
  "temperature": 18.4,
  "outdoorTemp": 22.1,
  "outdoorHumidity": 54.0,
  "weather": {
    "rainMmHr": 0.0,
    "weatherCode": 1000,
    "weatherText": "Klar",
    "tempMax": 24.5,
    "humidityPct": 54.0
  },
  "valves": [
    {
      "id": "valve1",
      "name": "Beet 1",
      "configured": true,
      "active": false,
      "consumption": 12.0,
      "targetConfigured": true,
      "targetLiters": 12.0,
      "soilMoisture": 42.5,
      "moistureUnit": "%",
      "intervalConfigured": true,
      "intervalDays": 2,
      "effectiveIntervalDays": 2,
      "waterFactor": 1.0,
      "evalReason": "Heute Max 24.5°C, Sensor/Aktuell 22.1°C/54%, Regen 0 mm/h, Hitzetage Woche 0, Faktor 1",
      "lastWateredConfigured": true,
      "lastWatered": 1796880600,
      "nextDueAt": 1797053400,
      "scheduleStatus": "Nächste Gießzeit: Morgen 06:30 Uhr (in 19.2 Std.)"
    }
  ],
  "lastDecision": "10.12.2026 06:30:05 – Beet 1: Starte 12 l (Faktor 1 – ...)",
  "autoIrrigation": true
}
```