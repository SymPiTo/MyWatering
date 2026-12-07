<?php

class Bewaesserung extends IPSModule
{
    public function Create(): void
    {
        parent::Create();

        // Eigene HTML-/Kachelansicht (module.html) für die Instanz aktivieren
        $this->SetVisualizationType(1);

        $this->RegisterPropertyInteger('LevelVariableID', 0);
        $this->RegisterPropertyInteger('TemperatureVariableID', 0);
        $this->RegisterPropertyInteger('CapacityLiters', 200);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Alte Nachrichten-Registrierungen entfernen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        // Neue Sensorvariablen abonnieren (VM_UPDATE = 10603)
        $levelID = $this->ReadPropertyInteger('LevelVariableID');
        if ($levelID > 0 && IPS_VariableExists($levelID)) {
            $this->RegisterMessage($levelID, VM_UPDATE);
        }

        $tempID = $this->ReadPropertyInteger('TemperatureVariableID');
        if ($tempID > 0 && IPS_VariableExists($tempID)) {
            $this->RegisterMessage($tempID, VM_UPDATE);
        }

        $this->UpdateVisualizationValue($this->buildPayload());
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === VM_UPDATE) {
            $this->UpdateVisualizationValue($this->buildPayload());
        }
    }

    public function GetVisualizationTile(): string
    {
        $module = file_get_contents(__DIR__ . '/module.html');
        if ($module === false) {
            return '';
        }

        // Aktuellen JSON-Payload als JS-String-Literal escapen und handleMessage() aufrufen
        $payloadJson = $this->buildPayload();
        $initialHandling = '<script>if (typeof handleMessage === "function") { handleMessage(' . json_encode($payloadJson, JSON_THROW_ON_ERROR) . '); }</script>';

        // Wichtig: Nach $module anhängen, damit handleMessage() bereits definiert ist
        return $module . $initialHandling;
    }

    public function RequestAction($Ident, $Value): void
    {
        if ($Ident === 'Refresh') {
            $this->UpdateVisualizationValue($this->buildPayload());
        }
    }

    private function buildPayload(): string
    {
        $levelID = $this->ReadPropertyInteger('LevelVariableID');
        $tempID = $this->ReadPropertyInteger('TemperatureVariableID');
        $capacity = max(1, $this->ReadPropertyInteger('CapacityLiters'));

        $levelPercent = 0.0;
        if ($levelID > 0 && IPS_VariableExists($levelID)) {
            $rawLevel = (float) GetValue($levelID);
            $levelPercent = max(0.0, min(100.0, $rawLevel));
        }

        $temperature = null;
        if ($tempID > 0 && IPS_VariableExists($tempID)) {
            $temperature = round((float) GetValue($tempID), 1);
        }

        $liters = round(($levelPercent / 100.0) * $capacity, 1);

        return json_encode([
            'levelPercent' => round($levelPercent, 1),
            'liters'       => $liters,
            'capacity'     => $capacity,
            'temperature'  => $temperature
        ], JSON_THROW_ON_ERROR);
    }
}
