<?php

declare(strict_types=1);

class Bewaesserung extends IPSModuleStrict
{
    private array $lastActiveStates = [];
    private array $valveOpenTracking = [];

    public function Create(): void
    {
        parent::Create();

        // Eigene HTML-/Kachelansicht (module.html) für die Instanz aktivieren
        $this->SetVisualizationType(1);

        // Regentonne & Wetter
        $this->RegisterPropertyInteger('LevelVariableID', 0);
        $this->RegisterPropertyInteger('TemperatureVariableID', 0);
        $this->RegisterPropertyInteger('CapacityLiters', 200);
        $this->RegisterPropertyInteger('WeatherForecastVariableID', 0);
        $this->RegisterPropertyInteger('CurrentWeatherVariableID', 0);

        // Optionaler Pfad für CSV-Log (leer = Standard im IPS-Logs-Verzeichnis)
        $this->RegisterPropertyString('CsvLogFilePath', '');

        // Pumpenüberwachung
        $this->RegisterPropertyInteger('PumpTimeoutSeconds', 60);
        $this->RegisterPropertyFloat('PumpMinFlowLiters', 0.2);

        // Automatische Bewässerung
        $this->RegisterPropertyBoolean('AutoIrrigationEnabled', false);
        $this->RegisterPropertyInteger('IrrigationStartHour', 6);
        $this->RegisterPropertyInteger('IrrigationStartMinute', 30);
        $this->RegisterPropertyBoolean('DynamicIntervalEnabled', true);

        // Frei konfigurierbare Grenzwerte
        $this->RegisterPropertyFloat('MaxSoilMoisturePercent', 55.0);
        $this->RegisterPropertyFloat('FrostMinTempC', 1.0);
        $this->RegisterPropertyFloat('ColdMaxTempC', 8.0);
        $this->RegisterPropertyFloat('HeatTempThresholdC', 30.0);
        $this->RegisterPropertyFloat('CoolTempThresholdC', 16.0);
        $this->RegisterPropertyInteger('HeatWeekDaysThreshold', 3);
        $this->RegisterPropertyFloat('RainTodayStopMmHr', 0.5);
        $this->RegisterPropertyFloat('RainTomorrowDampenMmHr', 2.0);

        // Bis zu 3 Bewässerungsventile inkl. Bodenfeuchtesensor
        $this->RegisterPropertyString('Valve1Name', 'Beet 1');
        $this->RegisterPropertyInteger('Valve1VariableID', 0);
        $this->RegisterPropertyInteger('Valve1ConsumptionVariableID', 0);
        $this->RegisterPropertyInteger('Valve1TargetVariableID', 0);
        $this->RegisterPropertyInteger('Valve1MoistureVariableID', 0);

        $this->RegisterPropertyString('Valve2Name', 'Beet 2');
        $this->RegisterPropertyInteger('Valve2VariableID', 0);
        $this->RegisterPropertyInteger('Valve2ConsumptionVariableID', 0);
        $this->RegisterPropertyInteger('Valve2TargetVariableID', 0);
        $this->RegisterPropertyInteger('Valve2MoistureVariableID', 0);

        $this->RegisterPropertyString('Valve3Name', 'Beet 3');
        $this->RegisterPropertyInteger('Valve3VariableID', 0);
        $this->RegisterPropertyInteger('Valve3ConsumptionVariableID', 0);
        $this->RegisterPropertyInteger('Valve3TargetVariableID', 0);
        $this->RegisterPropertyInteger('Valve3MoistureVariableID', 0);

        // Aussentemperatur & Feuchtesensor einbinden
        $this->RegisterPropertyInteger('OutdoorTemperatureVariableID', 0);
        $this->RegisterPropertyInteger('OutdoorHumidityVariableID', 0);

        // Echte Instanzvariablen für Intervall (in Tagen) und Zuletzt bewässert (Unix-Timestamp)
        for ($i = 1; $i <= 3; $i++) {
            $this->RegisterVariableInteger("Valve{$i}Interval", "Beet {$i} – Intervall (Tage)", '', 10 * $i);
            $this->EnableAction("Valve{$i}Interval");

            $this->RegisterVariableInteger("Valve{$i}LastWatered", "Beet {$i} – Zuletzt bewässert", '~UnixTimestamp', 10 * $i + 1);
        }

        // Diagnose & Pumpenfehler im Objektbaum sichtbar machen
        $this->RegisterVariableString('LastDecision', 'Letzte Automatik-Entscheidung', '', 90);
        $this->RegisterVariableBoolean('PumpError', 'Pumpenfehler', '~Alert', 91);
        $this->EnableAction('PumpError');
        $this->RegisterVariableString('PumpErrorMessage', 'Pumpenfehler-Meldung', '', 92);

        // Automatik ein-/ausschalten
        $this->RegisterVariableBoolean('AutoIrrigationActive', 'Automatik aktiv', '~Switch', 5);
        $this->EnableAction('AutoIrrigationActive');

        // Regelmäßige Prüfung (alle 15 Minuten = 900.000 ms), aktiv bei eingeschalteter Automatik
        $this->RegisterTimer('AutomationCheckTimer', 900000, 'IPS_RequestAction($_IPS[\'TARGET\'], \'CheckAutomation\', 0);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Namen der Instanzvariablen an die eingestellten Beetnamen anpassen
        for ($i = 1; $i <= 3; $i++) {
            $bedName = trim($this->ReadPropertyString("Valve{$i}Name"));
            if ($bedName === '') {
                $bedName = "Beet {$i}";
            }

            $intervalIdent = "Valve{$i}Interval";
            $intervalID = $this->GetIDForIdent($intervalIdent);
            if ($intervalID > 0) {
                IPS_SetName($intervalID, "{$bedName} – Intervall (Tage)");
                $this->EnableAction($intervalIdent);
            }

            $lastWateredIdent = "Valve{$i}LastWatered";
            $lastWateredID = $this->GetIDForIdent($lastWateredIdent);
            if ($lastWateredID > 0) {
                IPS_SetName($lastWateredID, "{$bedName} – Zuletzt bewässert");
            }
        }

        // Alte Nachrichten-Registrierungen entfernen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        // Aktuellen Zustand der Ventile & Verbrauchsstände initialisieren
        $this->lastActiveStates = [];
        $this->valveOpenTracking = [];
        $valveMeta = [
            'valve1' => ['Valve1VariableID', 'Valve1ConsumptionVariableID'],
            'valve2' => ['Valve2VariableID', 'Valve2ConsumptionVariableID'],
            'valve3' => ['Valve3VariableID', 'Valve3ConsumptionVariableID'],
        ];

        foreach ($valveMeta as $key => [$propValve, $propCons]) {
            $valveID = $this->ReadPropertyInteger($propValve);
            $consID = $this->ReadPropertyInteger($propCons);
            $isOpen = ($valveID > 0 && IPS_VariableExists($valveID))
                ? (bool) GetValue($valveID)
                : false;

            $this->lastActiveStates[$key] = $isOpen;

            if ($isOpen) {
                $consVal = ($consID > 0 && IPS_VariableExists($consID)) ? (float) GetValue($consID) : 0.0;
                $this->valveOpenTracking[$key] = [
                    'openedAt'         => time(),
                    'startConsumption' => is_finite($consVal) ? $consVal : 0.0,
                    'alerted'          => false,
                ];
            }
        }

        // Automatik-Schalter-Variable mit Default aus Property initialisieren
        $autoVarID = $this->GetIDForIdent('AutoIrrigationActive');
        if ($autoVarID > 0) {
            $autoActive = (bool) $this->GetValue('AutoIrrigationActive');
        } else {
            $autoActive = $this->ReadPropertyBoolean('AutoIrrigationEnabled');
        }

        // Relevante Variablen abonnieren (VM_UPDATE)
        $watchedIDs = [
            $this->ReadPropertyInteger('LevelVariableID'),
            $this->ReadPropertyInteger('TemperatureVariableID'),
            $this->ReadPropertyInteger('WeatherForecastVariableID'),
            $this->ReadPropertyInteger('CurrentWeatherVariableID'),
            $this->ReadPropertyInteger('Valve1VariableID'),
            $this->ReadPropertyInteger('Valve1ConsumptionVariableID'),
            $this->ReadPropertyInteger('Valve1TargetVariableID'),
            $this->ReadPropertyInteger('Valve1MoistureVariableID'),
            $this->ReadPropertyInteger('Valve2VariableID'),
            $this->ReadPropertyInteger('Valve2ConsumptionVariableID'),
            $this->ReadPropertyInteger('Valve2TargetVariableID'),
            $this->ReadPropertyInteger('Valve2MoistureVariableID'),
            $this->ReadPropertyInteger('Valve3VariableID'),
            $this->ReadPropertyInteger('Valve3ConsumptionVariableID'),
            $this->ReadPropertyInteger('Valve3TargetVariableID'),
            $this->ReadPropertyInteger('Valve3MoistureVariableID'),
            $this->ReadPropertyInteger('OutdoorTemperatureVariableID'),
            $this->ReadPropertyInteger('OutdoorHumidityVariableID'),
        ];

        if ($autoVarID > 0) {
            $watchedIDs[] = $autoVarID;
        }

        for ($i = 1; $i <= 3; $i++) {
            $intID = $this->GetIDForIdent("Valve{$i}Interval");
            if ($intID > 0) {
                $watchedIDs[] = $intID;
            }
            $lastID = $this->GetIDForIdent("Valve{$i}LastWatered");
            if ($lastID > 0) {
                $watchedIDs[] = $lastID;
            }
        }

        foreach ($watchedIDs as $varID) {
            if ($varID > 0 && IPS_VariableExists($varID)) {
                $this->RegisterMessage($varID, VM_UPDATE);
            }
        }

        // Timer-Intervall setzen (900.000 ms = 15 Min bei aktiver Automatik, sonst 0)
        $this->SetTimerInterval('AutomationCheckTimer', $autoActive ? 900000 : 0);

        $this->syncValveTransitionsAndTargets();
        if ($autoActive) {
            $this->runAutomaticIrrigationIfDue(false);
        }
        $this->UpdateVisualizationValue($this->buildPayload());
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === VM_UPDATE) {
            $this->syncValveTransitionsAndTargets();

            if ($this->isAutoIrrigationEnabled()) {
                $this->runAutomaticIrrigationIfDue(false);
            }

            $this->UpdateVisualizationValue($this->buildPayload());
        }
    }

    public function GetVisualizationTile(): string
    {
        $module = file_get_contents(__DIR__ . '/module.html');
        if ($module === false) {
            return '';
        }

        $payloadJson = $this->buildPayload();
        $initialHandling = '<script>if (typeof handleMessage === "function") { handleMessage(' . json_encode($payloadJson, JSON_THROW_ON_ERROR) . '); }</script>';

        return $module . $initialHandling;
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === 'LoadCsvLog') {
            $stats = $this->getIrrigationStatsFromCsv($this->getCsvLogPath(), 50);
            $payload = json_encode([
                'type'            => 'csvLogData',
                'irrigationStats' => $stats,
            ], JSON_THROW_ON_ERROR);

            $this->UpdateVisualizationValue($payload);
            return;
        }

        if ($Ident === 'ClearPumpError' || $Ident === 'PumpError') {
            $nextError = ($Ident === 'PumpError') ? (bool) $Value : false;
            $this->setPumpErrorState($nextError, $nextError ? null : '');
            $this->UpdateVisualizationValue($this->buildPayload());
            return;
        }

        if ($Ident === 'autoIrrigation') {
            $nextActive = (bool) $Value;
            if ($this->GetIDForIdent('AutoIrrigationActive') > 0) {
                $this->SetValue('AutoIrrigationActive', $nextActive);
            }
            $this->SetTimerInterval('AutomationCheckTimer', $nextActive ? 900000 : 0);
            if ($nextActive) {
                $this->runAutomaticIrrigationIfDue(false);
            }
            $this->UpdateVisualizationValue($this->buildPayload());
            return;
        }

        if ($Ident === 'Refresh') {
            $this->UpdateVisualizationValue($this->buildPayload());
            return;
        }

        if ($Ident === 'CheckAutomation') {
            $this->syncValveTransitionsAndTargets();
            if ($this->isAutoIrrigationEnabled()) {
                $this->runAutomaticIrrigationIfDue(true);
            }
            $this->UpdateVisualizationValue($this->buildPayload());
            return;
        }

        $valveMap = [
            'valve1' => $this->ReadPropertyInteger('Valve1VariableID'),
            'valve2' => $this->ReadPropertyInteger('Valve2VariableID'),
            'valve3' => $this->ReadPropertyInteger('Valve3VariableID'),
        ];

        if (isset($valveMap[$Ident])) {
            $varID = $valveMap[$Ident];
            if ($varID > 0 && IPS_VariableExists($varID)) {
                $this->writeVariableValue($varID, (bool) $Value);
                $this->syncValveTransitionsAndTargets();
                $this->UpdateVisualizationValue($this->buildPayload());
            }
            return;
        }

        $targetMap = [
            'target1' => $this->ReadPropertyInteger('Valve1TargetVariableID'),
            'target2' => $this->ReadPropertyInteger('Valve2TargetVariableID'),
            'target3' => $this->ReadPropertyInteger('Valve3TargetVariableID'),
        ];

        if (isset($targetMap[$Ident])) {
            $targetVarID = $targetMap[$Ident];
            if ($targetVarID > 0 && IPS_VariableExists($targetVarID)) {
                $newTarget = max(0.0, round((float) $Value, 1));
                $this->writeVariableValue($targetVarID, $newTarget);
                $this->syncValveTransitionsAndTargets();
                $this->UpdateVisualizationValue($this->buildPayload());
            }
            return;
        }

        $intervalIdentMap = [
            'interval1'      => 'Valve1Interval',
            'interval2'      => 'Valve2Interval',
            'interval3'      => 'Valve3Interval',
            'Valve1Interval' => 'Valve1Interval',
            'Valve2Interval' => 'Valve2Interval',
            'Valve3Interval' => 'Valve3Interval',
        ];

        if (isset($intervalIdentMap[$Ident])) {
            $ownIdent = $intervalIdentMap[$Ident];
            if ($this->GetIDForIdent($ownIdent) > 0) {
                $newInterval = max(0, min(365, (int) round((float) $Value)));
                $this->SetValue($ownIdent, $newInterval);
                $this->UpdateVisualizationValue($this->buildPayload());
            }
        }
    }

    private function setPumpErrorState(bool $hasError, ?string $message = null): void
    {
        if ($this->GetIDForIdent('PumpError') > 0) {
            $this->SetValue('PumpError', $hasError);
        }

        if ($message !== null && $this->GetIDForIdent('PumpErrorMessage') > 0) {
            $formatted = ($hasError && $message !== '')
                ? date('d.m.Y H:i:s') . ' – ' . $message
                : '';
            $this->SetValue('PumpErrorMessage', $formatted);
        }
    }

    private function getPumpErrorCsvPath(): string
    {
        $basePath = $this->getCsvLogPath();
        $dir = dirname($basePath);
        $name = pathinfo($basePath, PATHINFO_FILENAME);

        return $dir . DIRECTORY_SEPARATOR . $name . '_fehler.csv';
    }

    private function appendPumpErrorCsv(
        int $bedIndex,
        string $bedName,
        int $elapsedSec,
        float $flowedLiters,
        string $message
    ): void {
        $filePath = $this->getPumpErrorCsvPath();
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $needsHeader = !file_exists($filePath) || filesize($filePath) === 0;
        $row = [
            date('Y-m-d'),
            date('H:i:s'),
            (string) $bedIndex,
            str_replace([';', "\r", "\n"], [',', ' ', ' '], $bedName),
            (string) $elapsedSec,
            number_format($flowedLiters, 2, '.', ''),
            str_replace([';', "\r", "\n"], [',', ' ', ' '], $message),
        ];

        $content = '';
        if ($needsHeader) {
            $content .= "Datum;Uhrzeit;BeetNr;Beet;Dauer_s;Menge_l;Meldung\n";
        }
        $content .= implode(';', $row) . "\n";

        if (@file_put_contents($filePath, $content, FILE_APPEND | LOCK_EX) === false) {
            $this->LogMessage("Bewaesserung: Konnte Pumpenfehler-CSV nicht schreiben unter '{$filePath}'.", KL_WARNING);
        }
    }

    private function checkPumpFlow(): void
    {
        $timeout = max(5, $this->ReadPropertyInteger('PumpTimeoutSeconds'));
        $minFlow = max(0.0, $this->ReadPropertyFloat('PumpMinFlowLiters'));
        $now = time();

        $configs = [
            [1, 'valve1', 'Beet 1', 'Valve1Name', 'Valve1VariableID', 'Valve1ConsumptionVariableID'],
            [2, 'valve2', 'Beet 2', 'Valve2Name', 'Valve2VariableID', 'Valve2ConsumptionVariableID'],
            [3, 'valve3', 'Beet 3', 'Valve3Name', 'Valve3VariableID', 'Valve3ConsumptionVariableID'],
        ];

        foreach ($configs as [$bedIndex, $key, $defaultName, $propName, $propValve, $propCons]) {
            $valveID = $this->ReadPropertyInteger($propValve);
            $consID = $this->ReadPropertyInteger($propCons);
            $isOpen = ($valveID > 0 && IPS_VariableExists($valveID)) ? (bool) GetValue($valveID) : false;

            if (!$isOpen || !isset($this->valveOpenTracking[$key])) {
                unset($this->valveOpenTracking[$key]);
                continue;
            }

            $track = $this->valveOpenTracking[$key];
            $elapsed = max(0, $now - (int) $track['openedAt']);
            $currentCons = ($consID > 0 && IPS_VariableExists($consID)) ? (float) GetValue($consID) : 0.0;
            $flowed = is_finite($currentCons)
                ? max(0.0, $currentCons - (float) $track['startConsumption'])
                : 0.0;

            if ($flowed >= $minFlow) {
                $this->valveOpenTracking[$key]['alerted'] = false;
                continue;
            }

            if ($elapsed >= $timeout && !($track['alerted'] ?? false)) {
                $bedName = trim($this->ReadPropertyString($propName));
                if ($bedName === '') {
                    $bedName = $defaultName;
                }

                $msg = "{$bedName}: Kein Wasserfluss nach {$elapsed}s (nur " . round($flowed, 2) . " l)";
                $this->valveOpenTracking[$key]['alerted'] = true;

                $this->setPumpErrorState(true, $msg);
                $this->appendPumpErrorCsv($bedIndex, $bedName, $elapsed, $flowed, $msg);
                $this->recordDecision("FEHLER Pumpe – {$msg}");
                $this->LogMessage("Bewaesserung Pumpenüberwachung: {$msg}", KL_ERROR);
            }
        }
    }

    private function getCsvLogPath(): string
    {
        $configured = trim($this->ReadPropertyString('CsvLogFilePath'));
        if ($configured !== '') {
            return $configured;
        }

        $baseDir = function_exists('IPS_GetLogDir') && IPS_GetLogDir() !== ''
            ? rtrim(IPS_GetLogDir(), '/\\')
            : __DIR__;

        return $baseDir . DIRECTORY_SEPARATOR . 'bewaesserung_' . $this->InstanceID . '.csv';
    }

    private function logCompletedIrrigation(
        int $bedIndex,
        string $propName,
        string $defaultName,
        int $consVarID,
        int $targetVarID,
        int $moistureVarID
    ): void {
        $bedName = trim($this->ReadPropertyString($propName));
        if ($bedName === '') {
            $bedName = $defaultName;
        }

        $liters = null;
        if ($consVarID > 0 && IPS_VariableExists($consVarID)) {
            $cVal = (float) GetValue($consVarID);
            if (is_finite($cVal) && $cVal > 0.0) {
                $liters = round($cVal, 1);
            }
        }
        if ($liters === null && $targetVarID > 0 && IPS_VariableExists($targetVarID)) {
            $tVal = (float) GetValue($targetVarID);
            if (is_finite($tVal) && $tVal >= 0.0) {
                $liters = round($tVal, 1);
            }
        }

        $soilMoisture = $this->getPlausibleSensorFloat($moistureVarID, 'moisture', "Bodenfeuchte {$bedName}");
        $outdoorTemp = $this->getPlausibleSensorFloat(
            $this->ReadPropertyInteger('OutdoorTemperatureVariableID'),
            'temp',
            'Außentemperatur'
        );
        $outdoorHumidity = $this->getPlausibleSensorFloat(
            $this->ReadPropertyInteger('OutdoorHumidityVariableID'),
            'humidity',
            'Außenluftfeuchte'
        );

        $currentWeather = $this->getCurrentWeatherData();
        $forecastDays = $this->getForecastDaysData();

        $tempC = $outdoorTemp ?? ($currentWeather['temp'] ?? ($forecastDays[0]['temp'] ?? null));
        $humPct = $outdoorHumidity ?? ($currentWeather['humidityPct'] ?? ($forecastDays[0]['humidityPct'] ?? null));
        $rainMmHr = $currentWeather['rainMmHr'] ?? ($forecastDays[0]['rainMmHr'] ?? null);

        $this->appendIrrigationCsv(
            $this->getCsvLogPath(),
            $bedIndex,
            $bedName,
            $liters,
            $soilMoisture,
            $tempC !== null ? (float) $tempC : null,
            $humPct !== null ? (float) $humPct : null,
            $rainMmHr !== null ? (float) $rainMmHr : null
        );
    }

    private function appendIrrigationCsv(
        string $filePath,
        int $bedIndex,
        string $bedName,
        ?float $liters,
        ?float $soilMoisture,
        ?float $tempC,
        ?float $humidityPct,
        ?float $rainMmHr
    ): void {
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $needsHeader = !file_exists($filePath) || filesize($filePath) === 0;

        $row = [
            date('Y-m-d'),
            date('H:i:s'),
            (string) $bedIndex,
            str_replace([';', "\r", "\n"], [',', ' ', ' '], $bedName),
            $liters !== null ? number_format($liters, 1, '.', '') : '',
            $soilMoisture !== null ? number_format($soilMoisture, 1, '.', '') : '',
            $tempC !== null ? number_format($tempC, 1, '.', '') : '',
            $humidityPct !== null ? number_format($humidityPct, 1, '.', '') : '',
            $rainMmHr !== null ? number_format($rainMmHr, 2, '.', '') : '',
        ];

        $content = '';
        if ($needsHeader) {
            $content .= "Datum;Uhrzeit;BeetNr;Beet;Liter;Bodenfeuchte_%;Temperatur_C;Luftfeuchte_%;Regen_mm_h\n";
        }
        $content .= implode(';', $row) . "\n";

        if (@file_put_contents($filePath, $content, FILE_APPEND | LOCK_EX) === false) {
            $this->LogMessage("Bewaesserung: Konnte CSV-Log nicht schreiben unter '{$filePath}'.", KL_WARNING);
        }
    }

    private function getIrrigationStatsFromCsv(string $filePath, int $maxRecentRows = 50): array
    {
        $stats = [
            'totalLiters7d'  => 0.0,
            'totalLiters30d' => 0.0,
            'count30d'       => 0,
            'perBedLiters'   => [],
            'recent'         => [],
        ];

        if (!is_file($filePath) || !is_readable($filePath)) {
            return $stats;
        }

        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines) || count($lines) <= 1) {
            return $stats;
        }

        array_shift($lines);

        $now = time();
        $cut7d = $now - (7 * 86400);
        $cut30d = $now - (30 * 86400);

        foreach ($lines as $line) {
            $cols = str_getcsv($line, ';');
            if (count($cols) < 5) {
                continue;
            }

            [$dateStr, $timeStr, , $bedName, $litersStr] = $cols;
            $ts = strtotime("{$dateStr} {$timeStr}");
            $liters = is_numeric($litersStr) ? (float) $litersStr : 0.0;

            if ($ts !== false && $ts >= $cut30d) {
                $stats['totalLiters30d'] += $liters;
                $stats['count30d']++;
                $stats['perBedLiters'][$bedName] = round(($stats['perBedLiters'][$bedName] ?? 0.0) + $liters, 1);

                if ($ts >= $cut7d) {
                    $stats['totalLiters7d'] += $liters;
                }
            }

            $stats['recent'][] = [
                'date'         => $dateStr,
                'time'         => $timeStr,
                'bedName'      => $bedName,
                'liters'       => round($liters, 1),
                'soilMoisture' => isset($cols[5]) && $cols[5] !== '' && is_numeric($cols[5]) ? round((float) $cols[5], 1) : null,
                'tempC'        => isset($cols[6]) && $cols[6] !== '' && is_numeric($cols[6]) ? round((float) $cols[6], 1) : null,
                'humidityPct'  => isset($cols[7]) && $cols[7] !== '' && is_numeric($cols[7]) ? round((float) $cols[7], 1) : null,
                'rainMmHr'     => isset($cols[8]) && $cols[8] !== '' && is_numeric($cols[8]) ? round((float) $cols[8], 2) : null,
            ];
        }

        $stats['totalLiters7d'] = round($stats['totalLiters7d'], 1);
        $stats['totalLiters30d'] = round($stats['totalLiters30d'], 1);
        $stats['recent'] = array_reverse(array_slice($stats['recent'], -$maxRecentRows));

        return $stats;
    }

    private function extractFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('/-?\d+(?:[.,]\d+)?/', $value, $matches)) {
            return (float) str_replace(',', '.', $matches[0]);
        }
        return null;
    }

    private function parseForecastFromToday(string $jsonString): array
    {
        $decoded = json_decode($jsonString, true);
        if (!is_array($decoded)) {
            return [];
        }

        $days = [];
        foreach (array_values($decoded) as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $days[] = [
                'dayOffset'   => $idx,
                'weekday'     => (string) ($entry['weekday'] ?? ''),
                'weekdayNo'   => (int) ($entry['weekdayNo'] ?? -1),
                'temp'        => $this->extractFloat($entry['temperature'] ?? null),
                'tempMin'     => $this->extractFloat($entry['temperatureMin'] ?? null),
                'tempMax'     => $this->extractFloat($entry['temperatureMax'] ?? null),
                'windMs'      => $this->extractFloat($entry['windSpeed'] ?? null),
                'cloudPct'    => $this->extractFloat($entry['cloudCover'] ?? null),
                'humidityPct' => $this->extractFloat($entry['humidity'] ?? null),
                'uvIndex'     => $this->extractFloat($entry['uvIndex'] ?? null),
                'rainMmHr'    => $this->extractFloat($entry['rainIntensity'] ?? null),
                'weatherCode' => (int) ($entry['weatherCode'] ?? 0),
                'weatherText' => (string) ($entry['weatherText'] ?? ''),
            ];
        }

        return $days;
    }

    private function parseCurrentWeather(string $jsonString): ?array
    {
        $days = $this->parseForecastFromToday($jsonString);
        return !empty($days) ? $days[0] : null;
    }

    private function getCurrentWeatherData(): ?array
    {
        $currentVarID = $this->ReadPropertyInteger('CurrentWeatherVariableID');
        if ($currentVarID <= 0 || !IPS_VariableExists($currentVarID)) {
            return null;
        }
        $rawCurrent = (string) GetValue($currentVarID);
        if ($rawCurrent === '') {
            return null;
        }
        return $this->parseCurrentWeather($rawCurrent);
    }

    private function getForecastDaysData(): array
    {
        $weatherVarID = $this->ReadPropertyInteger('WeatherForecastVariableID');
        if ($weatherVarID <= 0 || !IPS_VariableExists($weatherVarID)) {
            return [];
        }
        $rawForecast = (string) GetValue($weatherVarID);
        if ($rawForecast === '') {
            return [];
        }
        return $this->parseForecastFromToday($rawForecast);
    }

    private function isSnowWeather(?array $weatherEntry): bool
    {
        if (!is_array($weatherEntry)) {
            return false;
        }
        $code = (int) ($weatherEntry['weatherCode'] ?? 0);
        $text = mb_strtolower((string) ($weatherEntry['weatherText'] ?? ''));

        if (($code >= 5000 && $code < 5200) || ($code >= 71 && $code <= 77) || ($code >= 85 && $code <= 86)) {
            return true;
        }
        return str_contains($text, 'schnee') || str_contains($text, 'snow') || str_contains($text, 'graupel');
    }

    private function countHeatDays(array $days): int
    {
        $heatDaysCount = 0;
        foreach ($days as $day) {
            $tMax = $day['tempMax'] ?? $day['temp'] ?? 0.0;
            if ($tMax >= 26.0) {
                $heatDaysCount++;
            }
        }
        return $heatDaysCount;
    }

    private function computeEffectiveIntervalDays(int $baseIntervalDays, array $days): int
    {
        if ($baseIntervalDays <= 0) {
            return 0;
        }

        if (!$this->ReadPropertyBoolean('DynamicIntervalEnabled') || empty($days)) {
            return $baseIntervalDays;
        }

        $today = $days[0];
        $todayMax = $today['tempMax'] ?? $today['temp'] ?? 20.0;
        $heatThreshold = $this->ReadPropertyFloat('HeatTempThresholdC');
        $coolThreshold = $this->ReadPropertyFloat('CoolTempThresholdC');
        $heatWeekDaysThreshold = max(1, $this->ReadPropertyInteger('HeatWeekDaysThreshold'));
        $heatDaysCount = $this->countHeatDays($days);

        $effective = $baseIntervalDays;

        if ($todayMax >= $heatThreshold || $heatDaysCount >= $heatWeekDaysThreshold) {
            $effective = max(1, $effective - 1);
        } elseif ($todayMax < $coolThreshold) {
            $effective = min(30, $effective + 1);
        }

        return $effective;
    }

    private function getOptionalFloatValue(int $varID): ?float
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) {
            return null;
        }
        $val = (float) GetValue($varID);
        return is_finite($val) ? $val : null;
    }

    private function evaluateForecastWeek(
        array $days,
        ?float $soilMoisturePct,
        ?float $sensorOutdoorTemp = null,
        ?float $sensorOutdoorHumidity = null,
        ?array $currentWeather = null
    ): array {
        $maxMoisture = $this->ReadPropertyFloat('MaxSoilMoisturePercent');
        $frostMinTemp = $this->ReadPropertyFloat('FrostMinTempC');
        $coldMaxTemp = $this->ReadPropertyFloat('ColdMaxTempC');
        $heatTemp = $this->ReadPropertyFloat('HeatTempThresholdC');
        $coolTemp = $this->ReadPropertyFloat('CoolTempThresholdC');
        $heatWeekDays = max(1, $this->ReadPropertyInteger('HeatWeekDaysThreshold'));
        $rainTodayStop = $this->ReadPropertyFloat('RainTodayStopMmHr');
        $rainTomorrowDampen = $this->ReadPropertyFloat('RainTomorrowDampenMmHr');

        if ($soilMoisturePct !== null && $soilMoisturePct >= $maxMoisture) {
            return ['factor' => 0.0, 'reason' => "Bodenfeuchte ausreichend ({$soilMoisturePct}% >= {$maxMoisture}%)"];
        }

        $effectiveCurrentTemp = $sensorOutdoorTemp ?? ($currentWeather['temp'] ?? null);
        $effectiveCurrentHum = $sensorOutdoorHumidity ?? ($currentWeather['humidityPct'] ?? null);
        $currentRain = $currentWeather['rainMmHr'] ?? null;

        if ($effectiveCurrentTemp !== null && $effectiveCurrentTemp <= $frostMinTemp) {
            $srcLabel = $sensorOutdoorTemp !== null ? 'Außensensor' : 'Aktuelles Wetter';
            return ['factor' => 0.0, 'reason' => "{$srcLabel} Frostgefahr ({$effectiveCurrentTemp}°C <= {$frostMinTemp}°C)"];
        }

        if ($this->isSnowWeather($currentWeather)) {
            $wText = $currentWeather['weatherText'] ?? 'Schneefall';
            return ['factor' => 0.0, 'reason' => "Aktuell Schneefall ({$wText}) – Bewässerung gesperrt"];
        }

        if ($currentRain !== null && $currentRain >= $rainTodayStop) {
            return ['factor' => 0.0, 'reason' => "Aktueller Niederschlag ({$currentRain} mm/h >= {$rainTodayStop} mm/h)"];
        }

        if (empty($days)) {
            if ($effectiveCurrentTemp === null && $effectiveCurrentHum === null && $currentWeather === null) {
                return ['factor' => 1.0, 'reason' => 'Keine Wetterdaten – Basis-Soll aktiv'];
            }

            $factor = 1.0;
            $refTemp = $effectiveCurrentTemp ?? 20.0;
            $refHum = $effectiveCurrentHum ?? 65.0;

            if ($refTemp < $coldMaxTemp) {
                return ['factor' => 0.0, 'reason' => "Aktuelle Temperatur unter Kältesperre ({$refTemp}°C < {$coldMaxTemp}°C)"];
            }

            if ($refTemp >= $heatTemp) {
                $factor += 0.25;
            } elseif ($refTemp >= max($coolTemp, $heatTemp - 6.0)) {
                $factor += 0.15;
            } elseif ($refTemp < $coolTemp) {
                $factor -= 0.20;
            }

            if ($refHum >= 85.0) {
                $factor -= 0.10;
            } elseif ($refHum < 45.0) {
                $factor += 0.10;
            }

            if ($currentRain !== null && $rainTodayStop > 0.0 && $currentRain > 0.0 && $currentRain < $rainTodayStop) {
                $factor -= 0.15;
            }

            $factor = max(0.0, min(1.5, round($factor, 2)));
            return [
                'factor' => $factor,
                'reason' => "Aktuell {$refTemp}°C, Feuchte {$refHum}%, Faktor {$factor}",
            ];
        }

        $heatDaysCount = $this->countHeatDays($days);

        $today = $days[0];
        $tomorrow = $days[1] ?? null;

        $todayMin = $today['tempMin'] ?? $today['temp'] ?? $effectiveCurrentTemp ?? 0.0;
        $todayMax = $today['tempMax'] ?? $today['temp'] ?? $effectiveCurrentTemp ?? 0.0;
        $todayRain = $today['rainMmHr'] ?? 0.0;
        $todayHum = $today['humidityPct'] ?? 80.0;
        $todayUv = $currentWeather['uvIndex'] ?? $today['uvIndex'] ?? 0.0;
        $tomorrowRain = $tomorrow['rainMmHr'] ?? 0.0;

        $checkMaxTemp = $effectiveCurrentTemp !== null ? max($todayMax, $effectiveCurrentTemp) : $todayMax;
        if ($todayMin <= $frostMinTemp || $checkMaxTemp < $coldMaxTemp) {
            return ['factor' => 0.0, 'reason' => "Zu kalt/Frostgefahr (Min: {$todayMin}°C <= {$frostMinTemp}°C, Max: {$checkMaxTemp}°C < {$coldMaxTemp}°C)"];
        }

        if ($todayRain >= $rainTodayStop) {
            return ['factor' => 0.0, 'reason' => "Niederschlag heute ({$todayRain} mm/h >= {$rainTodayStop} mm/h)"];
        }

        $effectiveMaxTemp = $effectiveCurrentTemp !== null ? max($todayMax, $effectiveCurrentTemp) : $todayMax;
        $effectiveHumidity = $effectiveCurrentHum ?? $todayHum;
        $effectiveRainToday = max($todayRain, $currentRain ?? 0.0);

        $factor = 1.0;
        if ($effectiveMaxTemp >= $heatTemp) {
            $factor += 0.25;
        } elseif ($effectiveMaxTemp >= max($coolTemp, $heatTemp - 6.0)) {
            $factor += 0.15;
        } elseif ($effectiveMaxTemp < $coolTemp) {
            $factor -= 0.20;
        }

        if ($effectiveHumidity >= 85.0) {
            $factor -= 0.10;
        } elseif ($effectiveHumidity < 45.0) {
            $factor += 0.10;
        }

        if ($todayUv >= 6.0) {
            $factor += 0.05;
        }

        if ($rainTodayStop > 0.0 && $effectiveRainToday > 0.0 && $effectiveRainToday < $rainTodayStop) {
            $factor -= 0.15;
        }

        if ($tomorrowRain >= $rainTomorrowDampen && ($soilMoisturePct === null || $soilMoisturePct >= ($maxMoisture - 20.0))) {
            $factor *= 0.5;
        }

        if ($heatDaysCount >= $heatWeekDays && $factor > 0.0) {
            $factor += 0.10;
        }

        $factor = max(0.0, min(1.5, round($factor, 2)));

        $currentInfo = '';
        if ($effectiveCurrentTemp !== null || $effectiveHumidity !== null) {
            $tStr = $effectiveCurrentTemp !== null ? "{$effectiveCurrentTemp}°C" : '-';
            $hStr = $effectiveHumidity !== null ? "{$effectiveHumidity}%" : '-';
            $src = ($sensorOutdoorTemp !== null || $sensorOutdoorHumidity !== null) ? 'Sensor/Aktuell' : 'Aktuell';
            $currentInfo = ", {$src} {$tStr}/{$hStr}";
        }

        return [
            'factor' => $factor,
            'reason' => "Heute Max {$todayMax}°C{$currentInfo}, Regen {$effectiveRainToday} mm/h, Hitzetage Woche {$heatDaysCount}, Faktor {$factor}",
        ];
    }

    private function isWithinIrrigationWindow(int $now): bool
    {
        $startHour = max(0, min(23, $this->ReadPropertyInteger('IrrigationStartHour')));
        $startMinute = max(0, min(59, $this->ReadPropertyInteger('IrrigationStartMinute')));

        $todayStart = mktime($startHour, $startMinute, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        $windowEnd = $todayStart + 7200;

        return ($now >= $todayStart && $now <= $windowEnd);
    }

    private function runAutomaticIrrigationIfDue(bool $ignoreWindow): void
    {
        $now = time();
        if (!$ignoreWindow && !$this->isWithinIrrigationWindow($now)) {
            return;
        }

        $forecastDays = $this->getForecastDaysData();
        $currentWeather = $this->getCurrentWeatherData();

        $outdoorTemp = $this->getPlausibleSensorFloat(
            $this->ReadPropertyInteger('OutdoorTemperatureVariableID'),
            'temp',
            'Außentemperatur'
        );
        $outdoorHumidity = $this->getPlausibleSensorFloat(
            $this->ReadPropertyInteger('OutdoorHumidityVariableID'),
            'humidity',
            'Außenluftfeuchte'
        );

        $levelID = $this->ReadPropertyInteger('LevelVariableID');
        $capacity = max(1, $this->ReadPropertyInteger('CapacityLiters'));
        $levelPercent = ($levelID > 0 && IPS_VariableExists($levelID))
            ? max(0.0, min(100.0, (float) GetValue($levelID)))
            : 0.0;
        $availableLiters = ($levelPercent / 100.0) * $capacity;

        $configs = [
            [1, 'valve1', 'Valve1VariableID', 'Valve1ConsumptionVariableID', 'Valve1TargetVariableID', 'Valve1MoistureVariableID'],
            [2, 'valve2', 'Valve2VariableID', 'Valve2ConsumptionVariableID', 'Valve2TargetVariableID', 'Valve2MoistureVariableID'],
            [3, 'valve3', 'Valve3VariableID', 'Valve3ConsumptionVariableID', 'Valve3TargetVariableID', 'Valve3MoistureVariableID'],
        ];

        foreach ($configs as [$bedIndex, $key, $propValve, $propCons, $propTarget, $propMoisture]) {
            $valveID = $this->ReadPropertyInteger($propValve);
            $targetVarID = $this->ReadPropertyInteger($propTarget);
            $moistureVarID = $this->ReadPropertyInteger($propMoisture);
            $intervalIdent = "Valve{$bedIndex}Interval";
            $lastWateredIdent = "Valve{$bedIndex}LastWatered";

            if ($valveID <= 0 || !IPS_VariableExists($valveID)) {
                continue;
            }
            if ($targetVarID <= 0 || !IPS_VariableExists($targetVarID)) {
                continue;
            }
            if ($this->GetIDForIdent($intervalIdent) <= 0) {
                continue;
            }

            $isOpen = (bool) GetValue($valveID);
            if ($isOpen) {
                $this->recordDecision("Beet {$bedIndex}: Ventil bereits geöffnet");
                continue;
            }

            $baseIntervalDays = max(0, (int) $this->GetValue($intervalIdent));
            if ($baseIntervalDays <= 0) {
                continue;
            }

            $effectiveIntervalDays = $this->computeEffectiveIntervalDays($baseIntervalDays, $forecastDays);
            if ($effectiveIntervalDays <= 0) {
                continue;
            }

            $lastWatered = ($this->GetIDForIdent($lastWateredIdent) > 0)
                ? (int) $this->GetValue($lastWateredIdent)
                : 0;

            if ($lastWatered > 0 && ($now - $lastWatered) < ($effectiveIntervalDays * 86400)) {
                $remainingDays = round((($effectiveIntervalDays * 86400) - ($now - $lastWatered)) / 86400, 1);
                $this->recordDecision("Beet {$bedIndex}: Intervall ({$effectiveIntervalDays}d) noch nicht abgelaufen (Rest ~{$remainingDays}d)");
                continue;
            }

            $baseTarget = (float) GetValue($targetVarID);
            if (!is_finite($baseTarget) || $baseTarget <= 0.0) {
                $this->recordDecision("Beet {$bedIndex}: Keine gültige Sollmenge (> 0 l) hinterlegt");
                continue;
            }

            $soilMoisture = $this->getPlausibleSensorFloat($moistureVarID, 'moisture', "Bodenfeuchte Beet {$bedIndex}");

            $eval = $this->evaluateForecastWeek($forecastDays, $soilMoisture, $outdoorTemp, $outdoorHumidity, $currentWeather);
            $plannedLiters = round($baseTarget * $eval['factor'], 1);

            if ($plannedLiters <= 0.0) {
                $this->recordDecision("Beet {$bedIndex}: 0 l geplant (Faktor {$eval['factor']} – {$eval['reason']})");
                continue;
            }

            if ($availableLiters < $plannedLiters) {
                $this->LogMessage(
                    "Bewaesserung Beet {$bedIndex}: Nicht genug Wasser in Tonne ({$availableLiters} l verfügbar, {$plannedLiters} l benötigt).",
                    KL_WARNING
                );
                $this->recordDecision("Beet {$bedIndex}: Zu wenig Wasser ({$availableLiters} l < {$plannedLiters} l)");
                continue;
            }

            $this->writeVariableValue($targetVarID, $plannedLiters);
            $this->writeVariableValue($valveID, true);
            $this->lastActiveStates[$key] = true;
            $availableLiters = max(0.0, $availableLiters - $plannedLiters);
            $this->recordDecision("Beet {$bedIndex}: Starte {$plannedLiters} l (Faktor {$eval['factor']} – {$eval['reason']})");
        }
    }

    private function writeVariableValue(int $varID, mixed $value): void
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) {
            return;
        }

        $variable = IPS_GetVariable($varID);
        $actionID = $variable['VariableCustomAction'] > 0
            ? $variable['VariableCustomAction']
            : $variable['VariableAction'];

        if ($actionID > 0) {
            RequestAction($varID, $value);
        } else {
            SetValue($varID, $value);
        }
    }

    private function recordLastWatered(string $lastWateredIdent): void
    {
        if ($this->GetIDForIdent($lastWateredIdent) <= 0) {
            return;
        }

        $this->SetValue($lastWateredIdent, time());
    }

    private function syncValveTransitionsAndTargets(): void
    {
        $configs = [
            [1, 'valve1', 'Beet 1', 'Valve1Name', 'Valve1VariableID', 'Valve1ConsumptionVariableID', 'Valve1TargetVariableID', 'Valve1MoistureVariableID', 'Valve1LastWatered'],
            [2, 'valve2', 'Beet 2', 'Valve2Name', 'Valve2VariableID', 'Valve2ConsumptionVariableID', 'Valve2TargetVariableID', 'Valve2MoistureVariableID', 'Valve2LastWatered'],
            [3, 'valve3', 'Beet 3', 'Valve3Name', 'Valve3VariableID', 'Valve3ConsumptionVariableID', 'Valve3TargetVariableID', 'Valve3MoistureVariableID', 'Valve3LastWatered'],
        ];

        foreach ($configs as [$bedIndex, $key, $defaultName, $propName, $propValve, $propCons, $propTarget, $propMoisture, $lastWateredIdent]) {
            $valveID = $this->ReadPropertyInteger($propValve);
            $consID = $this->ReadPropertyInteger($propCons);
            $targetVarID = $this->ReadPropertyInteger($propTarget);
            $moistureVarID = $this->ReadPropertyInteger($propMoisture);

            $isOpen = ($valveID > 0 && IPS_VariableExists($valveID))
                ? (bool) GetValue($valveID)
                : false;

            if (
                $isOpen
                && $valveID > 0 && IPS_VariableExists($valveID)
                && $consID > 0 && IPS_VariableExists($consID)
                && $targetVarID > 0 && IPS_VariableExists($targetVarID)
            ) {
                $target = (float) GetValue($targetVarID);
                $consumed = (float) GetValue($consID);

                if (is_finite($target) && $target > 0.0 && is_finite($consumed) && $consumed >= $target) {
                    $this->writeVariableValue($valveID, false);
                    $isOpen = false;
                }
            }

            $wasOpen = $this->lastActiveStates[$key] ?? false;
            $currentCons = ($consID > 0 && IPS_VariableExists($consID)) ? (float) GetValue($consID) : 0.0;

            if (!$wasOpen && $isOpen) {
                $this->valveOpenTracking[$key] = [
                    'openedAt'         => time(),
                    'startConsumption' => is_finite($currentCons) ? $currentCons : 0.0,
                    'alerted'          => false,
                ];
            } elseif ($wasOpen && !$isOpen) {
                unset($this->valveOpenTracking[$key]);
                $this->recordLastWatered($lastWateredIdent);
                $this->logCompletedIrrigation(
                    $bedIndex,
                    $propName,
                    $defaultName,
                    $consID,
                    $targetVarID,
                    $moistureVarID
                );
            }

            $this->lastActiveStates[$key] = $isOpen;
        }

        $this->checkPumpFlow();
    }

    private function getVariableUnit(int $varID, string $fallback = '%'): string
    {
        if ($varID <= 0 || !IPS_VariableExists($varID)) {
            return $fallback;
        }

        $varInfo = IPS_GetVariable($varID);
        $profileName = $varInfo['VariableCustomProfile'] !== ''
            ? $varInfo['VariableCustomProfile']
            : $varInfo['VariableProfile'];

        if ($profileName !== '' && IPS_VariableProfileExists($profileName)) {
            $profile = IPS_GetVariableProfile($profileName);
            $suffix = trim((string) ($profile['Suffix'] ?? ''));
            if ($suffix !== '') {
                return $suffix;
            }
        }

        return $fallback;
    }

    private function computeNextDueTimestamp(?int $lastWatered, int $effectiveIntervalDays, int $now): ?int
    {
        if ($effectiveIntervalDays <= 0) {
            return null;
        }

        $startHour = max(0, min(23, $this->ReadPropertyInteger('IrrigationStartHour')));
        $startMinute = max(0, min(59, $this->ReadPropertyInteger('IrrigationStartMinute')));

        if ($lastWatered === null || $lastWatered <= 0) {
            $candidate = mktime($startHour, $startMinute, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
            if ($candidate < $now) {
                $candidate = mktime($startHour, $startMinute, 0, (int) date('n', $now), (int) date('j', $now) + 1, (int) date('Y', $now));
            }
            return $candidate;
        }

        $dueBase = $lastWatered + ($effectiveIntervalDays * 86400);
        $dueDay = (int) date('j', $dueBase);
        $dueMonth = (int) date('n', $dueBase);
        $dueYear = (int) date('Y', $dueBase);

        $scheduled = mktime($startHour, $startMinute, 0, $dueMonth, $dueDay, $dueYear);
        if ($scheduled < $dueBase) {
            $scheduled = mktime($startHour, $startMinute, 0, $dueMonth, $dueDay + 1, $dueYear);
        }

        return $scheduled;
    }

    private function buildScheduleStatus(
        bool $configured,
        int $baseIntervalDays,
        int $effectiveIntervalDays,
        ?int $lastWatered,
        ?int $nextDueAt,
        float $waterFactor,
        string $evalReason,
        int $now
    ): string {
        if (!$configured) {
            return 'Ventil nicht konfiguriert';
        }
        if ($baseIntervalDays <= 0) {
            return 'Intervall-Automatik aus (0d)';
        }

        if ($nextDueAt !== null && $nextDueAt > $now) {
            $diffHours = ($nextDueAt - $now) / 3600.0;

            $todayKey = date('Y-m-d', $now);
            $tomorrowKey = date('Y-m-d', $now + 86400);
            $dueKey = date('Y-m-d', $nextDueAt);

            if ($dueKey === $todayKey) {
                $dayWord = 'Heute';
            } elseif ($dueKey === $tomorrowKey) {
                $dayWord = 'Morgen';
            } else {
                $dayWord = date('d.m.', $nextDueAt);
            }

            $clockWord = date('H:i', $nextDueAt);
            $relText = $diffHours < 24.0
                ? 'in ' . round($diffHours, 1) . ' Std.'
                : 'in ' . round($diffHours / 24.0, 1) . 'd';

            return "Nächste Gießzeit: {$dayWord} {$clockWord} Uhr ({$relText})";
        }

        if ($waterFactor <= 0.0) {
            $shortReason = trim($evalReason) !== '' ? $evalReason : 'Bedingungen nicht erfüllt';
            return "Heute kein Gießen – {$shortReason}";
        }

        $autoEnabled = $this->isAutoIrrigationEnabled();
        if (!$autoEnabled) {
            return "Fällig (Faktor {$waterFactor}) – Automatik ist deaktiviert";
        }

        return "Fällig im Zeitfenster (Faktor {$waterFactor})";
    }

    private function getValveState(
        int $bedIndex,
        string $key,
        string $defaultName,
        string $propName,
        string $propVarName,
        string $propConsumptionName,
        string $propTargetVarName,
        string $propMoistureVarName,
        array $forecastDays = [],
        ?float $outdoorTemp = null,
        ?float $outdoorHumidity = null,
        ?array $currentWeather = null
    ): array {
        $now = time();
        $varID = $this->ReadPropertyInteger($propVarName);
        $consumptionVarID = $this->ReadPropertyInteger($propConsumptionName);
        $targetVarID = $this->ReadPropertyInteger($propTargetVarName);
        $moistureVarID = $this->ReadPropertyInteger($propMoistureVarName);

        $intervalIdent = "Valve{$bedIndex}Interval";
        $lastWateredIdent = "Valve{$bedIndex}LastWatered";

        $name = trim($this->ReadPropertyString($propName));
        if ($name === '') {
            $name = $defaultName;
        }

        $configured = ($varID > 0 && IPS_VariableExists($varID));
        $active = $configured ? (bool) GetValue($varID) : false;

        $consumption = null;
        if ($consumptionVarID > 0 && IPS_VariableExists($consumptionVarID)) {
            $rawConsumption = (float) GetValue($consumptionVarID);
            if (is_finite($rawConsumption)) {
                $consumption = round($rawConsumption, 1);
            }
        }

        $targetConfigured = ($targetVarID > 0 && IPS_VariableExists($targetVarID));
        $targetLiters = null;
        if ($targetConfigured) {
            $rawTarget = (float) GetValue($targetVarID);
            if (is_finite($rawTarget)) {
                $targetLiters = max(0.0, round($rawTarget, 1));
            }
        }

        $soilMoisture = null;
        $moistureUnit = '%';
        if ($moistureVarID > 0 && IPS_VariableExists($moistureVarID)) {
            $rawMoisture = $this->getPlausibleSensorFloat($moistureVarID, 'moisture', "Bodenfeuchte {$name}");
            if ($rawMoisture !== null) {
                $soilMoisture = round($rawMoisture, 1);
            }
            $moistureUnit = $this->getVariableUnit($moistureVarID, '%');
        }

        $intervalConfigured = ($this->GetIDForIdent($intervalIdent) > 0);
        $intervalDays = null;
        if ($intervalConfigured) {
            $intervalDays = max(0, min(365, (int) $this->GetValue($intervalIdent)));
        }

        $baseIntervalDays = $intervalDays ?? 0;
        $effectiveIntervalDays = $baseIntervalDays > 0
            ? $this->computeEffectiveIntervalDays($baseIntervalDays, $forecastDays)
            : 0;

        $eval = $this->evaluateForecastWeek(
            $forecastDays,
            $soilMoisture,
            $outdoorTemp,
            $outdoorHumidity,
            $currentWeather
        );

        $lastWateredConfigured = ($this->GetIDForIdent($lastWateredIdent) > 0);
        $lastWatered = null;
        if ($lastWateredConfigured) {
            $rawLast = (int) $this->GetValue($lastWateredIdent);
            if ($rawLast > 0) {
                $lastWatered = $rawLast;
            }
        }

        $nextDueAt = $this->computeNextDueTimestamp($lastWatered, $effectiveIntervalDays, $now);
        $scheduleStatus = $this->buildScheduleStatus(
            $configured,
            $baseIntervalDays,
            $effectiveIntervalDays,
            $lastWatered,
            $nextDueAt,
            (float) $eval['factor'],
            (string) $eval['reason'],
            $now
        );

        return [
            'id'                    => $key,
            'name'                  => $name,
            'configured'            => $configured,
            'active'                => $active,
            'consumption'           => $consumption,
            'targetConfigured'      => $targetConfigured,
            'targetLiters'          => $targetLiters,
            'soilMoisture'          => $soilMoisture,
            'moistureUnit'          => $moistureUnit,
            'intervalConfigured'    => $intervalConfigured,
            'intervalDays'          => $intervalDays,
            'effectiveIntervalDays' => $effectiveIntervalDays,
            'waterFactor'           => $eval['factor'],
            'evalReason'            => $eval['reason'],
            'lastWateredConfigured' => $lastWateredConfigured,
            'lastWatered'           => $lastWatered,
            'nextDueAt'             => $nextDueAt,
            'scheduleStatus'        => $scheduleStatus,
        ];
    }

    private function buildPayload(): string
    {
        $levelID = $this->ReadPropertyInteger('LevelVariableID');
        $tempID = $this->ReadPropertyInteger('TemperatureVariableID');
        $capacity = max(1, $this->ReadPropertyInteger('CapacityLiters'));

        $levelPercent = 0.0;
        if ($levelID > 0 && IPS_VariableExists($levelID)) {
            $rawLevel = (float) GetValue($levelID);
            if (is_finite($rawLevel)) {
                $levelPercent = max(0.0, min(100.0, $rawLevel));
            }
        }

        $temperature = null;
        if ($tempID > 0 && IPS_VariableExists($tempID)) {
            $rawTemp = $this->getPlausibleSensorFloat($tempID, 'temp', 'Tonnentemperatur');
            if ($rawTemp !== null) {
                $temperature = round($rawTemp, 1);
            }
        }

        $liters = round(($levelPercent / 100.0) * $capacity, 1);

        $forecastDays = $this->getForecastDaysData();
        $currentWeather = $this->getCurrentWeatherData();

        $sensorOutdoorTemp = $this->getPlausibleSensorFloat(
            $this->ReadPropertyInteger('OutdoorTemperatureVariableID'),
            'temp',
            'Außentemperatur'
        );
        $sensorOutdoorHumidity = $this->getPlausibleSensorFloat(
            $this->ReadPropertyInteger('OutdoorHumidityVariableID'),
            'humidity',
            'Außenluftfeuchte'
        );

        $effectiveOutdoorTemp = $sensorOutdoorTemp
            ?? ($currentWeather['temp'] ?? null)
            ?? ($forecastDays[0]['temp'] ?? $forecastDays[0]['tempMax'] ?? null);

        $effectiveOutdoorHumidity = $sensorOutdoorHumidity
            ?? ($currentWeather['humidityPct'] ?? null)
            ?? ($forecastDays[0]['humidityPct'] ?? null);

        $displayWeather = null;
        if ($currentWeather !== null || !empty($forecastDays)) {
            $baseForecast = $forecastDays[0] ?? [];
            $curr = $currentWeather ?? [];
            $displayWeather = [
                'rainMmHr'    => $curr['rainMmHr'] ?? $baseForecast['rainMmHr'] ?? 0.0,
                'weatherCode' => !empty($curr['weatherCode']) ? $curr['weatherCode'] : ($baseForecast['weatherCode'] ?? 0),
                'weatherText' => ($curr['weatherText'] ?? '') !== '' ? $curr['weatherText'] : ($baseForecast['weatherText'] ?? ''),
                'tempMax'     => $baseForecast['tempMax'] ?? $curr['temp'] ?? null,
                'humidityPct' => $effectiveOutdoorHumidity,
            ];
        }

        $valveDefinitions = [
            [1, 'valve1', 'Beet 1', 'Valve1Name', 'Valve1VariableID', 'Valve1ConsumptionVariableID', 'Valve1TargetVariableID', 'Valve1MoistureVariableID'],
            [2, 'valve2', 'Beet 2', 'Valve2Name', 'Valve2VariableID', 'Valve2ConsumptionVariableID', 'Valve2TargetVariableID', 'Valve2MoistureVariableID'],
            [3, 'valve3', 'Beet 3', 'Valve3Name', 'Valve3VariableID', 'Valve3ConsumptionVariableID', 'Valve3TargetVariableID', 'Valve3MoistureVariableID'],
        ];

        $valves = [];
        foreach ($valveDefinitions as [$bedIndex, $key, $defaultName, $propName, $propVarName, $propConsumptionName, $propTargetVarName, $propMoistureVarName]) {
            $valves[] = $this->getValveState(
                $bedIndex,
                $key,
                $defaultName,
                $propName,
                $propVarName,
                $propConsumptionName,
                $propTargetVarName,
                $propMoistureVarName,
                $forecastDays,
                $sensorOutdoorTemp,
                $sensorOutdoorHumidity,
                $currentWeather
            );
        }

        $lastDecision = ($this->GetIDForIdent('LastDecision') > 0)
            ? (string) $this->GetValue('LastDecision')
            : '';

        $pumpError = ($this->GetIDForIdent('PumpError') > 0)
            ? (bool) $this->GetValue('PumpError')
            : false;

        $pumpErrorMessage = ($this->GetIDForIdent('PumpErrorMessage') > 0)
            ? (string) $this->GetValue('PumpErrorMessage')
            : '';

        return json_encode([
            'levelPercent'     => round($levelPercent, 1),
            'liters'           => $liters,
            'capacity'         => $capacity,
            'temperature'      => $temperature,
            'outdoorTemp'      => $effectiveOutdoorTemp !== null ? round($effectiveOutdoorTemp, 1) : null,
            'outdoorHumidity'  => $effectiveOutdoorHumidity !== null ? round($effectiveOutdoorHumidity, 1) : null,
            'weather'          => $displayWeather,
            'valves'           => $valves,
            'lastDecision'     => $lastDecision,
            'autoIrrigation'   => $this->isAutoIrrigationEnabled(),
            'pumpError'        => $pumpError,
            'pumpErrorMessage' => $pumpErrorMessage,
        ], JSON_THROW_ON_ERROR);
    }

    private function isPlausibleTemperature(?float $tempC): bool
    {
        if ($tempC === null || !is_finite($tempC)) {
            return false;
        }
        return ($tempC >= -40.0 && $tempC <= 60.0);
    }

    private function isPlausibleHumidity(?float $humidityPct): bool
    {
        if ($humidityPct === null || !is_finite($humidityPct)) {
            return false;
        }
        return ($humidityPct >= 0.0 && $humidityPct <= 100.0);
    }

    private function getPlausibleSensorFloat(int $varID, string $kind, string $label): ?float
    {
        $raw = $this->getOptionalFloatValue($varID);
        if ($raw === null) {
            return null;
        }

        $valid = match ($kind) {
            'temp'     => $this->isPlausibleTemperature($raw),
            'humidity' => $this->isPlausibleHumidity($raw),
            'moisture' => $this->isPlausibleHumidity($raw),
            default    => true,
        };

        if (!$valid) {
            $this->LogMessage(
                "Bewaesserung Diagnose: Unplausibler Sensorwert bei {$label} ({$raw}) – Wert wird verworfen.",
                KL_WARNING
            );
            return null;
        }

        return $raw;
    }

    private function recordDecision(string $summary): void
    {
        $line = date('d.m.Y H:i:s') . ' – ' . $summary;
        if ($this->GetIDForIdent('LastDecision') > 0) {
            $this->SetValue('LastDecision', $line);
        }
    }

    private function isAutoIrrigationEnabled(): bool
    {
        if ($this->GetIDForIdent('AutoIrrigationActive') > 0) {
            return (bool) $this->GetValue('AutoIrrigationActive');
        }
        return $this->ReadPropertyBoolean('AutoIrrigationEnabled');
    }
}