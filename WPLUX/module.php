<?php

require_once __DIR__ . '/ModbusSHI.php';
require_once __DIR__ . '/Visualization.php';
require_once __DIR__ . '/WebEEV.php';
require_once __DIR__ . '/DataSources.php';
require_once __DIR__ . '/MeasurementLabels.php';
require_once __DIR__ . '/Configuration.php';
require_once __DIR__ . '/Firmware.php';
require_once __DIR__ . '/VariablePresentation.php';

// Abort obsolete callbacks as soon as their Symcon interface disappears.
class LuxtronikInstanceUnavailable extends Exception {}

class Luxtronik extends IPSModuleStrict
{
    use LuxtronikModbusSHI;
    use LuxtronikVisualization;
    use LuxtronikWebEEV;
    use LuxtronikDataSources;
    use LuxtronikMeasurementLabels;
    use LuxtronikConfiguration;
    use LuxtronikFirmware;
    use LuxtronikVariablePresentation;

    private const SOCKET_TIMEOUT = 5.0;
    private const MAX_RESPONSE_VALUES = 65536;

    private $updateTimer;


    public function Create(): void
    {
        parent::Create();
        $this->SetVisualizationType(
            defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')
                ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN
                : 1
        );

        $this->RegisterPropertyString('CommunicationMode', 'java');
        $this->RegisterPropertyString('MeasurementBulkSource', 'java');
        $this->RegisterPropertyInteger('ModbusPort', 502);
        $this->RegisterPropertyInteger('ModbusUnitID', 1);
        $this->RegisterPropertyInteger('ModbusTimeout', 500);
        $this->RegisterPropertyBoolean('ModbusJavaSupplement', true);
        $this->RegisterPropertyBoolean('ModbusReadSupplement', false);
        $this->RegisterPropertyBoolean('ShowAdvancedModbusPoints', false);
        $this->RegisterPropertyString('SHIControlList', '[]');
        $this->RegisterPropertyBoolean('AdvancedSourceSelection', false);
        // Retained for saved configurations; COP source selection is now automatic.
        $this->RegisterPropertyBoolean('InternalCOP', true);

        $this->RegisterPropertyString('IPAddress', '0.0.0.0');
        $this->RegisterPropertyInteger('Port', 8889);
        $this->RegisterPropertyBoolean('InstanceStatus', true);
        $this->RegisterPropertyString('IDListe', '[]');
        $this->RegisterPropertyInteger('UpdateInterval', 0); 
        $this->RegisterPropertyBoolean('HeizungVisible', false);
        $this->RegisterPropertyBoolean('KuehlungVisible', false);
        $this->RegisterPropertyBoolean('SchwimmbadVisible', false);
        $this->RegisterPropertyBoolean('WarmwasserVisible', false);
        $this->RegisterPropertyBoolean('TempsetVisible', false);
        $this->RegisterPropertyBoolean('WWsetVisible', false);
        $this->RegisterPropertyBoolean('RBEsetVisible', false);
        $this->RegisterPropertyInteger('kwin', 0);
        $this->RegisterPropertyInteger('kwhin', 0);
        $this->RegisterPropertyInteger('kwhout', 0);
        $this->RegisterPropertyBoolean('JAZAnnualReset', false);
        $this->RegisterPropertyInteger('HZ_TimerWeekVisible', 0);
        $this->RegisterPropertyInteger('HZ_TimerWeekendVisible', 0);
        $this->RegisterPropertyInteger('HZ_TimerDayVisible', 0);
        $this->RegisterPropertyInteger('BW_TimerWeekVisible', 0);
        $this->RegisterPropertyInteger('BW_TimerWeekendVisible', 0);
        $this->RegisterPropertyInteger('BW_TimerDayVisible', 0);
        $this->RegisterPropertyString('SelectedIDs', '[]');

        //Attribute als unsichtbare Variablen
        $this->RegisterAttributeFloat("start_value_out", 0);
        $this->RegisterAttributeFloat("start_kwh_in", 0);
        $this->RegisterAttributeString('JAZMeters', '');
        $this->RegisterAttributeInteger('JAZSince', 0);
        $this->RegisterAttributeInteger('JAZLastReset', 0);
        $this->RegisterAttributeString('JAZHeatCounters', '');
        $this->RegisterAttributeString('JAZElectricityCounters', '');
        $this->RegisterAttributeInteger('JAZNextResetYear', 0);
        $this->RegisterAttributeString('LoggedControllerFault', '');

        // Timer für Aktualisierung registrieren
        $this->RegisterTimer('UpdateTimer', 0, 'WPLUX_Update(' . $this->InstanceID . ');');  
        $this->CreateVisualization();
    }

    public function Migrate(string $JSONData): string
    {
        // Niemals entfernen!
        parent::Migrate($JSONData);

        // Alte Persistenz dekodieren
        $data = json_decode($JSONData, true);
        if (!is_array($data)) return '';
        $visualizationChanged = $this->MigrateVisualizationSettings($data);
        if (!isset($data['configuration']['IDListe'])) {
            // Nichts zu tun
            return $visualizationChanged ? json_encode($data) : '';
        }

        // Only migrate complete legacy lists. Never discard broken rows or source preferences.
        $encoded = $data['configuration']['IDListe'];
        $rows = is_string($encoded) ? json_decode($encoded, true) : null;
        if (is_array($rows) && array_is_list($rows) && str_starts_with(ltrim($encoded), '[')) {
            $changed = false;
            foreach ($rows as $key => $row) {
                if (is_int($row) || (is_string($row) && ctype_digit($row))) {
                    $rows[$key] = ['id' => (int)$row, 'enabled' => true];
                    $changed = true;
                } elseif (is_array($row) && isset($row['id']) && !array_key_exists('enabled', $row)
                    && !array_key_exists('visualizationFooter', $row)) {
                    $rows[$key]['enabled'] = true;
                    $changed = true;
                }
            }
            if ($changed && $this->ValidSelectionRows($rows)) {
                $data['configuration']['IDListe'] = json_encode($rows, JSON_THROW_ON_ERROR);
                return json_encode($data, JSON_THROW_ON_ERROR);
            }
        }
        return $visualizationChanged ? json_encode($data) : '';
    }

    private function ValidSelectionRows(array $rows): bool
    {
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) return false;
            // Old footer-only rows are neither an activation nor a deselection.
            $footerOnly = !array_key_exists('enabled', $row) && is_bool($row['visualizationFooter'] ?? null);
            if (!$footerOnly && !is_bool($row['enabled'] ?? null)) return false;
            $id = $row['id'];
            if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int)$id <= 0 || isset($seen[(int)$id])) return false;
            if (isset($row['preferredSource']) && !in_array($row['preferredSource'], ['java', 'websocket', 'modbus', ''], true)) return false;
            $seen[(int)$id] = true;
        }
        return true;
    }

    private function InvalidSelectionProperty(): ?string
    {
        foreach (['IDListe', 'SHIControlList'] as $name) {
            $raw = $this->ReadPropertyString($name);
            $rows = json_decode($raw, true);
            if (!str_starts_with(ltrim($raw), '[') || !is_array($rows) || !array_is_list($rows)
                || !$this->ValidSelectionRows($rows)) return $name;
        }
        return null;
    }

    private function DeviceAddressConfigured(): bool
    {
        return !in_array(trim($this->ReadPropertyString('IPAddress')),['','0.0.0.0','::'],true);
    }

    public function ApplyChanges(): void
    {
         //Never delete this line!
        parent::ApplyChanges();
        $this->RunWithInstanceInterface(fn() => $this->ApplyInstanceChanges(), 'Konfiguration');
    }

    private function ApplyInstanceChanges(): void
    {
        $this->SetVisualizationType(
            defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')
                ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN
                : 1
        );
        $this->SetTimerInterval('UpdateTimer', 0);
        $this->DisableSHIActions();
        $invalid = $this->InvalidSelectionProperty();
        if ($invalid !== null) {
            $this->SetStatus(205);
            $this->LogMessage('Ungültige Auswahlliste ' . $invalid . '. Variablen bleiben erhalten. Bitte die gesicherte Konfiguration wiederherstellen.', KL_ERROR);
            return;
        }
        // Preserve a pending year change across restarts, even after an outage.
        $next = $this->ReadAttributeInteger('JAZNextResetYear');
        if (!$this->ReadPropertyBoolean('JAZAnnualReset')) {
            if ($next) $this->WriteAttributeInteger('JAZNextResetYear', 0);
        } elseif (!$next) {
            $this->WriteAttributeInteger('JAZNextResetYear', (int)date('Y') + 1);
        }
        $this->SyncWebVariableSelection();
        $this->UpdateStoredVariablePresentations();
        $this->RefreshVisualization(true);

        if (!$this->ReadPropertyBoolean('InstanceStatus')) {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(104); // Instanz inaktiv -> Ausrufezeichen im Objektbaum
            $this->SendDebug('Instanz', 'Modul ist deaktiviert', 0);
            return;
        }

        $this->SetStatus($this->DeviceAddressConfigured() ? 102 : 104);
        $this->SyncSHIReadVariables();
        // Only an explicit deselection on Apply may remove a Java measurement.
        foreach ($this->MeasurementRows() as $row) {
            $id = (int)$row['id'];
            if (($row['enabled'] ?? null) === false && $id < self::MAX_RESPONSE_VALUES) {
                $this->DeleteVariableIfExists($this->JavaVariableIdent($id));
            }
        }

        // Überprüfen, ob die Checkboxen im Konfigurationsformuler zum erstellen der Variablen aktiviert sind
        $heizungVisible = $this->ReadPropertyBoolean('HeizungVisible');
        $kuehlungVisible = $this->ReadPropertyBoolean('KuehlungVisible');
        $warmwasserVisible = $this->ReadPropertyBoolean('WarmwasserVisible');
        $schwimmbadVisible = $this->ReadPropertyBoolean('SchwimmbadVisible');
        $tempsetVisible = $this->SharedNumericControlEnabled('Anpassung_Temp');
        $wwsetVisible = $this->SharedNumericControlEnabled('Anpassung_WW');
        $rbesetVisible = $this->SharedNumericControlEnabled('Anpassung_RBE');
        $jazVarId = $this->ExternalMeterID('kwhin');
        $hz_timerWeekVisible = $this->ReadPropertyInteger('HZ_TimerWeekVisible');
        $hz_timerWeekendVisible = $this->ReadPropertyInteger('HZ_TimerWeekendVisible');
        $hz_timerDayVisible = $this->ReadPropertyInteger('HZ_TimerDayVisible');
        $bw_timerWeekVisible = $this->ReadPropertyInteger('BW_TimerWeekVisible');
        $bw_timerWeekendVisible = $this->ReadPropertyInteger('BW_TimerWeekendVisible');
        $bw_timerDayVisible = $this->ReadPropertyInteger('BW_TimerDayVisible');

        // Steuervariablen erstellen und senden an die Funktion RequestAction
        if ($heizungVisible) 
        {
            $this->RegisterNativeControlVariable('Mode_Heizung', 'Modus Heizung', 0);
            $this->EnableAction('Mode_Heizung');
        } 
        else 
        {
            $this->UnregisterVariable('Mode_Heizung');
        }

        if ($warmwasserVisible) 
        {
            $this->RegisterNativeControlVariable('Mode_WW', 'Modus Warmwasser', 1);
            $this->EnableAction('Mode_WW');
        } 
        else 
        {
            $this->UnregisterVariable('Mode_WW');
        }

        if ($kuehlungVisible) 
        {
            $this->RegisterNativeControlVariable('Mode_Kuehlung', 'Modus Kühlung', 2);
            $this->EnableAction('Mode_Kuehlung');
        } 
        else 
        {
            $this->UnregisterVariable('Mode_Kuehlung');
        }

        if ($tempsetVisible) 
        {
            $this->RegisterNativeControlVariable('Anpassung_Temp', 'Temperaturkorrektur', 3);
            $this->EnableAction('Anpassung_Temp');
        } 
        else 
        {
            $this->UnregisterNativeNumericControl('Anpassung_Temp');
        }

        if ($wwsetVisible) 
        {
            $this->RegisterNativeControlVariable('Anpassung_WW', 'Warmwasser Soll', 4);
            $this->EnableAction('Anpassung_WW');
        } 
        else 
        {
            $this->UnregisterNativeNumericControl('Anpassung_WW');
        }

        if ($schwimmbadVisible) 
        {
            $this->RegisterNativeControlVariable('Mode_Schwimmbad', 'Modus Schwimmbad', 5);
            $this->EnableAction('Mode_Schwimmbad');
        } 
        else 
        {
            $this->UnregisterVariable('Mode_Schwimmbad');
        }

        if ($rbesetVisible) 
        {
            $this->RegisterNativeControlVariable('Anpassung_RBE', 'Raumtemperatur Soll', 6);
            $this->EnableAction('Anpassung_RBE');
        } 
        else 
        {
            $this->UnregisterNativeNumericControl('Anpassung_RBE');
        }

        $created = $this->RegisterNativeControlVariable('copfaktor', 'COP-Faktor', 7);
        if ($created) {
            $this->SetValueIfChanged('copfaktor', 0);
        }

        if ($jazVarId !== 0 && IPS_VariableExists($jazVarId)) {
            $created = $this->RegisterNativeControlVariable('jazfaktor', 'JAZ-Faktor', 8);
            if ($created) {
                $this->SetValueIfChanged('jazfaktor', 0);
            }
        } elseif ($jazVarId > 0) {
            $this->SendDebug('JAZ', 'Stromzähler fehlt. Bisheriger JAZ-Wert bleibt erhalten.', 0);
        }

        //Variabelerstellung Timer Woche Heizung

        if ($hz_timerWeekVisible >= 0 && $hz_timerWeekVisible <= 3) 
        {
            $ids = [];
            
            if ($hz_timerWeekVisible === 3) 
            {
                $ids = 
                [
                    'set_223' => 'Timer Heizung Woche von (1)', 'set_224' => 'Timer Heizung Woche bis (1)',
                    'set_225' => 'Timer Heizung Woche von (2)', 'set_226' => 'Timer Heizung Woche bis (2)',
                    'set_227' => 'Timer Heizung Woche von (3)', 'set_228' => 'Timer Heizung Woche bis (3)'
                ];
            } 
            elseif ($hz_timerWeekVisible === 2) 
            {
                {
                    $ids =
                    [
                        'set_227', 'set_228' //abgewählte Timer löschen
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }

                }
                $ids = 
                [
                    'set_223' => 'Timer Heizung Woche von (1)', 'set_224' => 'Timer Heizung Woche bis (1)', 'set_225' => 'Timer Heizung Woche von (2)', 'set_226' => 'Timer Heizung Woche bis (2)'
                ];
            }
            elseif ($hz_timerWeekVisible === 1) 
            {

                {
                    $ids =
                    [
                        'set_225', 'set_226', 'set_227', 'set_228' //abgewählte Timer löschen
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }

                }
                $ids = 
                [
                    'set_223' => 'Timer Heizung Woche von (1)', 'set_224' => 'Timer Heizung Woche bis (1)'
                ];

            }
            
            $position = -60;

            foreach ($ids as $id => $name) 
            {
                $this->RegisterNativeControlVariable($id, $name, $position++);
                $this->EnableAction($id);
            }
        } 
        
        if ($hz_timerWeekVisible === 0) //alle Timer löschen wenn Option deaktiviert
        {
            $ids =
            [
                'set_223', 'set_224', 'set_225', 'set_226', 'set_227', 'set_228'
            ];
            
            foreach ($ids as $id) 
            {
                $this->UnregisterVariable($id);
            }
        }

        //Variabelerstellung Timer Mo-Fr/Sa+So Heizung

        if ($hz_timerWeekendVisible >= 0 && $hz_timerWeekendVisible <= 3) 
        {
            $ids = [];
            
            if ($hz_timerWeekendVisible === 3) 
            {
                $ids = 
                [
                'set_229' => 'Timer Heizung Mo-Fr von (1)', 'set_230' => 'Timer Heizung Mo-Fr bis (1)', 'set_231' => 'Timer Heizung Mo-Fr von (2)', 'set_232' => 'Timer Heizung Mo-Fr bis (2)', 
				'set_233' => 'Timer Heizung Mo-Fr von (3)', 'set_234' => 'Timer Heizung Mo-Fr bis (3)', 'set_235' => 'Timer Heizung Sa+So von (1)', 'set_236' => 'Timer Heizung Sa+So bis (1)', 
				'set_237' => 'Timer Heizung Sa+So von (2)', 'set_238' => 'Timer Heizung Sa+So bis (2)', 'set_239' => 'Timer Heizung Sa+So von (3)', 'set_240' => 'Timer Heizung Sa+So bis (3)'
                ];
            } 
            elseif ($hz_timerWeekendVisible === 2) 
            {
                {
                    $ids = 
                    [
                        'set_233', 'set_234', 'set_239', 'set_240' //abgewählte Timer löschen
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                    'set_229' => 'Timer Heizung Mo-Fr von (1)', 'set_230' => 'Timer Heizung Mo-Fr bis (1)', 'set_231' => 'Timer Heizung Mo-Fr von (2)', 'set_232' => 'Timer Heizung Mo-Fr bis (2)', 
					'set_235' => 'Timer Heizung Sa+So von (1)', 'set_236' => 'Timer Heizung Sa+So bis (1)', 'set_237' => 'Timer Heizung Sa+So von (2)', 'set_238' => 'Timer Heizung Sa+So bis (2)'
                ];
            }
            elseif ($hz_timerWeekendVisible === 1) 
            {
                {
                    $ids =
                    [
                        'set_231', 'set_232', 'set_233', 'set_234','set_237', 'set_238', 'set_239', 'set_240' //abgewählte Timer löschen
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                    'set_229' => 'Timer Heizung Mo-Fr von (1)', 'set_230' => 'Timer Heizung Mo-Fr bis (1)', 'set_235' => 'Timer Heizung Sa+So von (1)', 'set_236' => 'Timer Heizung Sa+So bis (1)'
                ];
            }
            
            $position = -56; //ab dieser Position im Objektbaum einordnen

            foreach ($ids as $id => $name) 
            {
                $this->RegisterNativeControlVariable($id, $name, $position++);
                $this->EnableAction($id);
            }
        } 
        if ($hz_timerWeekendVisible === 0) //alle Timer löschen wenn Option deaktiviert
        {
            $ids = ['set_229', 'set_230', 'set_231', 'set_232', 'set_233', 'set_234', 'set_235', 'set_236', 'set_237', 'set_238', 'set_239', 'set_240'];
            
            foreach ($ids as $id) 
            {
                $this->UnregisterVariable($id);
            }
        }

        //Variabelerstellung Timer Tage Heizung

        if ($hz_timerDayVisible >= 0 && $hz_timerDayVisible <= 3) 
{
            $ids = [];
            
            if ($hz_timerDayVisible === 3) 
            {
                $ids = 
                [
                'set_241' => 'Timer Heizung Sonntag von (1)', 'set_242' => 'Timer Heizung Sonntag bis (1)', 'set_243' => 'Timer Heizung Sonntag von (2)', 'set_244' => 'Timer Heizung Sonntag bis (2)', 'set_245' => 'Timer Heizung Sonntag von (3)', 'set_246' => 'Timer Heizung Sonntag bis (3)',
                'set_247' => 'Timer Heizung Montag von (1)', 'set_248' => 'Timer Heizung Montag bis (1)', 'set_249' => 'Timer Heizung Montag von (2)', 'set_250' => 'Timer Heizung Montag bis (2)', 'set_251' => 'Timer Heizung Montag von (3)', 'set_252' => 'Timer Heizung Montag bis (3)',
                'set_253' => 'Timer Heizung Dienstag von (1)', 'set_254' => 'Timer Heizung Dienstag bis (1)', 'set_255' => 'Timer Heizung Dienstag von (2)', 'set_256' => 'Timer Heizung Dienstag bis (2)', 'set_257' => 'Timer Heizung Dienstag von (3)', 'set_258' => 'Timer Heizung Dienstag bis (3)',
                'set_259' => 'Timer Heizung Mittwoch von (1)', 'set_260' => 'Timer Heizung Mittwoch bis (1)', 'set_261' => 'Timer Heizung Mittwoch von (2)', 'set_262' => 'Timer Heizung Mittwoch bis (2)', 'set_263' => 'Timer Heizung Mittwoch von (3)', 'set_264' => 'Timer Heizung Mittwoch bis (3)',
                'set_265' => 'Timer Heizung Donnerstag von (1)', 'set_266' => 'Timer Heizung Donnerstag bis (1)', 'set_267' => 'Timer Heizung Donnerstag von (2)', 'set_268' => 'Timer Heizung Donnerstag bis (2)', 'set_269' => 'Timer Heizung Donnerstag von (3)', 'set_270' => 'Timer Heizung Donnerstag bis (3)',
                'set_271' => 'Timer Heizung Freitag von (1)', 'set_272' => 'Timer Heizung Freitag bis (1)', 'set_273' => 'Timer Heizung Freitag von (2)', 'set_274' => 'Timer Heizung Freitag bis (2)', 'set_275' => 'Timer Heizung Freitag von (3)', 'set_276' => 'Timer Heizung Freitag bis (3)',
                'set_277' => 'Timer Heizung Samstag von (1)', 'set_278' => 'Timer Heizung Samstag bis (1)', 'set_279' => 'Timer Heizung Samstag von (2)', 'set_280' => 'Timer Heizung Samstag bis (2)', 'set_281' => 'Timer Heizung Samstag von (3)', 'set_282' => 'Timer Heizung Samstag bis (3)'
                ];
            } 
            elseif ($hz_timerDayVisible === 2) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_245', 'set_246', 'set_251', 'set_252', 'set_257', 'set_258', 'set_263', 'set_264', 'set_269', 'set_270', 'set_275', 'set_276', 'set_281', 'set_282'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                    'set_241' => 'Timer Heizung Sonntag von (1)', 'set_242' => 'Timer Heizung Sonntag bis (1)', 'set_243' => 'Timer Heizung Sonntag von (2)', 'set_244' => 'Timer Heizung Sonntag bis (2)',
					'set_247' => 'Timer Heizung Montag von (1)', 'set_248' => 'Timer Heizung Montag bis (1)', 'set_249' => 'Timer Heizung Montag von (2)', 'set_250' => 'Timer Heizung Montag bis (2)',
					'set_253' => 'Timer Heizung Dienstag von (1)', 'set_254' => 'Timer Heizung Dienstag bis (1)', 'set_255' => 'Timer Heizung Dienstag von (2)', 'set_256' => 'Timer Heizung Dienstag bis (2)',
					'set_259' => 'Timer Heizung Mittwoch von (1)', 'set_260' => 'Timer Heizung Mittwoch bis (1)', 'set_261' => 'Timer Heizung Mittwoch von (2)', 'set_262' => 'Timer Heizung Mittwoch bis (2)',
					'set_265' => 'Timer Heizung Donnerstag von (1)', 'set_266' => 'Timer Heizung Donnerstag bis (1)', 'set_267' => 'Timer Heizung Donnerstag von (2)', 'set_268' => 'Timer Heizung Donnerstag bis (2)',
					'set_271' => 'Timer Heizung Freitag von (1)', 'set_272' => 'Timer Heizung Freitag bis (1)', 'set_273' => 'Timer Heizung Freitag von (2)', 'set_274' => 'Timer Heizung Freitag bis (2)',
					'set_277' => 'Timer Heizung Samstag von (1)', 'set_278' => 'Timer Heizung Samstag bis (1)', 'set_279' => 'Timer Heizung Samstag von (2)', 'set_280' => 'Timer Heizung Samstag bis (2)'
                ];
            }
            elseif ($hz_timerDayVisible === 1) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_243', 'set_244', 'set_245', 'set_246', 'set_249', 'set_250', 'set_251', 'set_252', 'set_255', 'set_256', 'set_257', 'set_258', 'set_261', 'set_262','set_263', 'set_264',
                    'set_267', 'set_268', 'set_269', 'set_270', 'set_273', 'set_274', 'set_275', 'set_276', 'set_279', 'set_280', 'set_281', 'set_282'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                    'set_241' => 'Timer Heizung Sonntag von (1)', 'set_242' => 'Timer Heizung Sonntag bis (1)', 'set_247' => 'Timer Heizung Montag von (1)', 'set_248' => 'Timer Heizung Montag bis (1)', 'set_253' => 'Timer Heizung Dienstag von (1)', 'set_254' => 'Timer Heizung Dienstag bis (1)',
					'set_259' => 'Timer Heizung Mittwoch von (1)', 'set_260' => 'Timer Heizung Mittwoch bis (1)', 'set_265' => 'Timer Heizung Donnerstag von (1)', 'set_266' => 'Timer Heizung Donnerstag bis (1)', 'set_271' => 'Timer Heizung Freitag von (1)', 'set_272' => 'Timer Heizung Freitag bis (1)',
					'set_277' => 'Timer Heizung Samstag von (1)', 'set_278' => 'Timer Heizung Samstag bis (1)'
                ];
            }
            
            $position = -42; //ab dieser Position im Objektbaum einordnen

            foreach ($ids as $id => $name) 
            {
                $this->RegisterNativeControlVariable($id, $name, $position++);
                $this->EnableAction($id);
            }
        } 
        if ($hz_timerDayVisible === 0) //alle Timer löschen wenn Option deaktiviert
        {
            $ids = 
			[
			'set_241', 'set_242', 'set_243', 'set_244', 'set_245', 'set_246', 'set_247', 'set_248', 'set_249', 'set_250', 'set_251', 'set_252', 'set_253', 'set_254', 'set_255', 'set_256', 'set_257', 'set_258', 'set_259', 'set_260', 'set_261', 'set_262','set_263', 'set_264',
            'set_265', 'set_266', 'set_267', 'set_268', 'set_269', 'set_270', 'set_271', 'set_272', 'set_273', 'set_274', 'set_275', 'set_276', 'set_277', 'set_278', 'set_279', 'set_280', 'set_281', 'set_282'
			];
            
            foreach ($ids as $id) 
            {
                $this->UnregisterVariable($id);
            }
        }

        //Variabelerstellung Timer Woche Warmwasser

        if ($bw_timerWeekVisible >= 0 && $bw_timerWeekVisible <= 5) 
        {
            $ids = [];
            
            if ($bw_timerWeekVisible === 5) 
            {
                $ids = 
                [
                'set_406' => 'Timer Warmwasser Woche von (1)', 'set_407' => 'Timer Warmwasser Woche bis (1)', 'set_408' => 'Timer Warmwasser Woche von (2)', 'set_409' => 'Timer Warmwasser Woche bis (2)', 'set_410' => 'Timer Warmwasser Woche von (3)', 
                'set_411' => 'Timer Warmwasser Woche bis (3)', 'set_412' => 'Timer Warmwasser Woche von (4)', 'set_413' => 'Timer Warmwasser Woche bis (4)', 'set_414' => 'Timer Warmwasser Woche von (5)', 'set_415' => 'Timer Warmwasser Woche bis (5)'
                ];
            } 
            elseif ($bw_timerWeekVisible === 4) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_414', 'set_415'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_406' => 'Timer Warmwasser Woche von (1)', 'set_407' => 'Timer Warmwasser Woche bis (1)', 'set_408' => 'Timer Warmwasser Woche von (2)', 'set_409' => 'Timer Warmwasser Woche bis (2)', 'set_410' => 'Timer Warmwasser Woche von (3)', 
                'set_411' => 'Timer Warmwasser Woche bis (3)', 'set_412' => 'Timer Warmwasser Woche von (4)', 'set_413' => 'Timer Warmwasser Woche bis (4)'
                ];
            }
            elseif ($bw_timerWeekVisible === 3) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_412', 'set_413', 'set_414', 'set_415'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_406' => 'Timer Warmwasser Woche von (1)', 'set_407' => 'Timer Warmwasser Woche bis (1)', 'set_408' => 'Timer Warmwasser Woche von (2)', 'set_409' => 'Timer Warmwasser Woche bis (2)', 'set_410' => 'Timer Warmwasser Woche von (3)', 
                'set_411' => 'Timer Warmwasser Woche bis (3)'
                ];
            }
			elseif ($bw_timerWeekVisible === 2) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_410', 'set_411', 'set_412', 'set_413', 'set_414', 'set_415'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_406' => 'Timer Warmwasser Woche von (1)', 'set_407' => 'Timer Warmwasser Woche bis (1)', 'set_408' => 'Timer Warmwasser Woche von (2)', 'set_409' => 'Timer Warmwasser Woche bis (2)'
                ];
            }
            elseif ($bw_timerWeekVisible === 1) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_408', 'set_409', 'set_410', 'set_411', 'set_412', 'set_413', 'set_414', 'set_415'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                    'set_406' => 'Timer Warmwasser Woche von (1)', 'set_407' => 'Timer Warmwasser Woche bis (1)'
                ];
            }
            
            $position = -160; //ab dieser Position im Objektbaum einordnen

            foreach ($ids as $id => $name) 
            {
                $this->RegisterNativeControlVariable($id, $name, $position++);
                $this->EnableAction($id);
            }
        } 

        if ($bw_timerWeekVisible === 0) //alle Timer löschen wenn Option deaktiviert
        {
            $ids = 
			[
			'set_406', 'set_407', 'set_408', 'set_409', 'set_410', 'set_411', 'set_412', 'set_413', 'set_414', 'set_415'
			];
            
            foreach ($ids as $id) 
            {
                $this->UnregisterVariable($id);
            }
        }

        //Variabelerstellung Timer Mo-Fr/Sa+So Warmwasser

        if ($bw_timerWeekendVisible >= 0 && $bw_timerWeekendVisible <= 5) 
        {
            $ids = [];
            
            if ($bw_timerWeekendVisible === 5) 
            {
                $ids = 
                [
                'set_416' => 'Timer Warmwasser Mo-Fr von (1)', 'set_417' => 'Timer Warmwasser Mo-Fr bis (1)',  'set_418' => 'Timer Warmwasser Mo-Fr von (2)', 'set_419' => 'Timer Warmwasser Mo-Fr bis (2)', 'set_420' => 'Timer Warmwasser Mo-Fr von (3)', 'set_421' => 'Timer Warmwasser Mo-Fr bis (3)', 
                'set_422' => 'Timer Warmwasser Mo-Fr von (4)', 'set_423' => 'Timer Warmwasser Mo-Fr bis (4)', 'set_424' => 'Timer Warmwasser Mo-Fr von (5)', 'set_425' => 'Timer Warmwasser Mo-Fr bis (5)', 'set_426' => 'Timer Warmwasser Sa+So von (1)', 'set_427' => 'Timer Warmwasser Sa+So bis (1)', 
                'set_428' => 'Timer Warmwasser Sa+So von (2)', 'set_429' => 'Timer Warmwasser Sa+So bis (2)', 'set_430' => 'Timer Warmwasser Sa+So von (3)', 'set_431' => 'Timer Warmwasser Sa+So bis (3)', 'set_432' => 'Timer Warmwasser Sa+So von (4)', 'set_433' => 'Timer Warmwasser Sa+So bis (4)',
                'set_434' => 'Timer Warmwasser Sa+So von (5)', 'set_435' => 'Timer Warmwasser Sa+So bis (5)'
                ];
            } 
            elseif ($bw_timerWeekendVisible === 4) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_424', 'set_425', 'set_434', 'set_435'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_416' => 'Timer Warmwasser Mo-Fr von (1)', 'set_417' => 'Timer Warmwasser Mo-Fr bis (1)',  'set_418' => 'Timer Warmwasser Mo-Fr von (2)', 'set_419' => 'Timer Warmwasser Mo-Fr bis (2)', 'set_420' => 'Timer Warmwasser Mo-Fr von (3)', 'set_421' => 'Timer Warmwasser Mo-Fr bis (3)', 
                'set_422' => 'Timer Warmwasser Mo-Fr von (4)', 'set_423' => 'Timer Warmwasser Mo-Fr bis (4)', 'set_426' => 'Timer Warmwasser Sa+So von (1)', 'set_427' => 'Timer Warmwasser Sa+So bis (1)', 'set_428' => 'Timer Warmwasser Sa+So von (2)', 'set_429' => 'Timer Warmwasser Sa+So bis (2)', 
				'set_430' => 'Timer Warmwasser Sa+So von (3)', 'set_431' => 'Timer Warmwasser Sa+So bis (3)', 'set_432' => 'Timer Warmwasser Sa+So von (4)', 'set_433' => 'Timer Warmwasser Sa+So bis (4)'
                ];
            }
            elseif ($bw_timerWeekendVisible === 3) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_422', 'set_423', 'set_424', 'set_425', 'set_432', 'set_433', 'set_434', 'set_435'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_416' => 'Timer Warmwasser Mo-Fr von (1)', 'set_417' => 'Timer Warmwasser Mo-Fr bis (1)',  'set_418' => 'Timer Warmwasser Mo-Fr von (2)', 'set_419' => 'Timer Warmwasser Mo-Fr bis (2)', 'set_420' => 'Timer Warmwasser Mo-Fr von (3)', 'set_421' => 'Timer Warmwasser Mo-Fr bis (3)', 
                'set_426' => 'Timer Warmwasser Sa+So von (1)', 'set_427' => 'Timer Warmwasser Sa+So bis (1)', 'set_428' => 'Timer Warmwasser Sa+So von (2)', 'set_429' => 'Timer Warmwasser Sa+So bis (2)', 'set_430' => 'Timer Warmwasser Sa+So von (3)', 'set_431' => 'Timer Warmwasser Sa+So bis (3)'
                ];
            }
			elseif ($bw_timerWeekendVisible === 2) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_420', 'set_421', 'set_422', 'set_423', 'set_424', 'set_425', 'set_430', 'set_431', 'set_432', 'set_433', 'set_434', 'set_435'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_416' => 'Timer Warmwasser Mo-Fr von (1)', 'set_417' => 'Timer Warmwasser Mo-Fr bis (1)',  'set_418' => 'Timer Warmwasser Mo-Fr von (2)', 'set_419' => 'Timer Warmwasser Mo-Fr bis (2)', 
                'set_426' => 'Timer Warmwasser Sa+So von (1)', 'set_427' => 'Timer Warmwasser Sa+So bis (1)', 'set_428' => 'Timer Warmwasser Sa+So von (2)', 'set_429' => 'Timer Warmwasser Sa+So bis (2)'
                ];
            }
            elseif ($bw_timerWeekendVisible === 1) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_418', 'set_419', 'set_420', 'set_421', 'set_422', 'set_423', 'set_424', 'set_425', 'set_428', 'set_429', 'set_430', 'set_431', 'set_432', 'set_433', 'set_434', 'set_435'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids =
                [
                    'set_416' => 'Timer Warmwasser Mo-Fr von (1)', 'set_417' => 'Timer Warmwasser Mo-Fr bis (1)', 'set_426' => 'Timer Warmwasser Sa+So von (1)', 'set_427' => 'Timer Warmwasser Sa+So bis (1)'
                ];
            }
            
            $position = -150; //ab dieser Position im Objektbaum einordnen

            foreach ($ids as $id => $name) 
            {
                $this->RegisterNativeControlVariable($id, $name, $position++);
                $this->EnableAction($id);
            }
        } 
        if ($bw_timerWeekendVisible === 0) //alle Timer löschen wenn Option deaktiviert
        {
            $ids = 
			[
			'set_416', 'set_417', 'set_418', 'set_419', 'set_420', 'set_421', 'set_422', 'set_423', 'set_424', 'set_425', 'set_426', 'set_427', 'set_428', 'set_429', 'set_430', 'set_431', 'set_432', 'set_433', 'set_434', 'set_435'
			];
            
            foreach ($ids as $id) 
            {
                $this->UnregisterVariable($id);
            }
        }

        //Variabelerstellung Timer Tage Warmwasser

        if ($bw_timerDayVisible >= 0 && $bw_timerDayVisible <= 5) 
        {
            $ids = [];
            
            if ($bw_timerDayVisible === 5) 
            {
                $ids = 
                [
                'set_436' => 'Timer Warmwasser Sonntag von (1)', 'set_437' => 'Timer Warmwasser Sonntag bis (1)', 'set_438' => 'Timer Warmwasser Sonntag von (2)', 'set_439' => 'Timer Warmwasser Sonntag bis (2)', 'set_440' => 'Timer Warmwasser Sonntag von (3)',
                'set_441' => 'Timer Warmwasser Sonntag bis (3)', 'set_442' => 'Timer Warmwasser Sonntag von (4)', 'set_443' => 'Timer Warmwasser Sonntag bis (4)', 'set_444' => 'Timer Warmwasser Sonntag von (5)', 'set_445' => 'Timer Warmwasser Sonntag bis (5)',
                'set_446' => 'Timer Warmwasser Montag von (1)', 'set_447' => 'Timer Warmwasser Montag bis (1)', 'set_448' => 'Timer Warmwasser Montag von (2)', 'set_449' => 'Timer Warmwasser Montag bis (2)', 'set_450' => 'Timer Warmwasser Montag von (3)',
                'set_451' => 'Timer Warmwasser Montag bis (3)', 'set_452' => 'Timer Warmwasser Montag von (4)', 'set_453' => 'Timer Warmwasser Montag bis (4)', 'set_454' => 'Timer Warmwasser Montag von (5)', 'set_455' => 'Timer Warmwasser Montag bis (5)',
                'set_456' => 'Timer Warmwasser Dienstag von (1)', 'set_457' => 'Timer Warmwasser Dienstag bis (1)', 'set_458' => 'Timer Warmwasser Dienstag von (2)', 'set_459' => 'Timer Warmwasser Dienstag bis (2)', 'set_460' => 'Timer Warmwasser Dienstag von (3)',
                'set_461' => 'Timer Warmwasser Dienstag bis (3)', 'set_462' => 'Timer Warmwasser Dienstag von (4)', 'set_463' => 'Timer Warmwasser Dienstag bis (4)', 'set_464' => 'Timer Warmwasser Dienstag von (5)', 'set_465' => 'Timer Warmwasser Dienstag bis (5)',
                'set_466' => 'Timer Warmwasser Mittwoch von (1)', 'set_467' => 'Timer Warmwasser Mittwoch bis (1)', 'set_468' => 'Timer Warmwasser Mittwoch von (2)', 'set_469' => 'Timer Warmwasser Mittwoch bis (2)', 'set_470' => 'Timer Warmwasser Mittwoch von (3)',
                'set_471' => 'Timer Warmwasser Mittwoch bis (3)', 'set_472' => 'Timer Warmwasser Mittwoch von (4)', 'set_473' => 'Timer Warmwasser Mittwoch bis (4)', 'set_474' => 'Timer Warmwasser Mittwoch von (5)', 'set_475' => 'Timer Warmwasser Mittwoch bis (5)',
                'set_476' => 'Timer Warmwasser Donnerstag von (1)', 'set_477' => 'Timer Warmwasser Donnerstag bis (1)', 'set_478' => 'Timer Warmwasser Donnerstag von (2)', 'set_479' => 'Timer Warmwasser Donnerstag bis (2)', 'set_480' => 'Timer Warmwasser Donnerstag von (3)',
                'set_481' => 'Timer Warmwasser Donnerstag bis (3)', 'set_482' => 'Timer Warmwasser Donnerstag von (4)', 'set_483' => 'Timer Warmwasser Donnerstag bis (4)', 'set_484' => 'Timer Warmwasser Donnerstag von (5)', 'set_485' => 'Timer Warmwasser Donnerstag bis (5)',
                'set_486' => 'Timer Warmwasser Freitag von (1)', 'set_487' => 'Timer Warmwasser Freitag bis (1)', 'set_488' => 'Timer Warmwasser Freitag von (2)', 'set_489' => 'Timer Warmwasser Freitag bis (2)', 'set_490' => 'Timer Warmwasser Freitag von (3)',
                'set_491' => 'Timer Warmwasser Freitag bis (3)', 'set_492' => 'Timer Warmwasser Freitag von (4)', 'set_493' => 'Timer Warmwasser Freitag bis (4)', 'set_494' => 'Timer Warmwasser Freitag von (5)', 'set_495' => 'Timer Warmwasser Freitag bis (5)',
                'set_496' => 'Timer Warmwasser Samstag von (1)', 'set_497' => 'Timer Warmwasser Samstag bis (1)', 'set_498' => 'Timer Warmwasser Samstag von (2)', 'set_499' => 'Timer Warmwasser Samstag bis (2)', 'set_500' => 'Timer Warmwasser Samstag von (3)',
                'set_501' => 'Timer Warmwasser Samstag bis (3)', 'set_502' => 'Timer Warmwasser Samstag von (4)', 'set_503' => 'Timer Warmwasser Samstag bis (4)', 'set_504' => 'Timer Warmwasser Samstag von (5)', 'set_505' => 'Timer Warmwasser Samstag bis (5)'
                ];
            } 
            elseif ($bw_timerDayVisible === 4) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_444', 'set_445', 'set_454', 'set_455', 'set_464', 'set_465', 'set_474', 'set_475', 'set_484', 'set_485', 'set_494', 'set_495', 'set_504', 'set_505'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_436' => 'Timer Warmwasser Sonntag von (1)', 'set_437' => 'Timer Warmwasser Sonntag bis (1)', 'set_438' => 'Timer Warmwasser Sonntag von (2)', 'set_439' => 'Timer Warmwasser Sonntag bis (2)', 'set_440' => 'Timer Warmwasser Sonntag von (3)',
                'set_441' => 'Timer Warmwasser Sonntag bis (3)', 'set_442' => 'Timer Warmwasser Sonntag von (4)', 'set_443' => 'Timer Warmwasser Sonntag bis (4)', 'set_446' => 'Timer Warmwasser Montag von (1)', 'set_447' => 'Timer Warmwasser Montag bis (1)', 
				'set_448' => 'Timer Warmwasser Montag von (2)', 'set_449' => 'Timer Warmwasser Montag bis (2)', 'set_450' => 'Timer Warmwasser Montag von (3)', 'set_451' => 'Timer Warmwasser Montag bis (3)', 'set_452' => 'Timer Warmwasser Montag von (4)', 'set_453' => 'Timer Warmwasser Montag bis (4)',
                'set_456' => 'Timer Warmwasser Dienstag von (1)', 'set_457' => 'Timer Warmwasser Dienstag bis (1)', 'set_458' => 'Timer Warmwasser Dienstag von (2)', 'set_459' => 'Timer Warmwasser Dienstag bis (2)', 'set_460' => 'Timer Warmwasser Dienstag von (3)',
                'set_461' => 'Timer Warmwasser Dienstag bis (3)', 'set_462' => 'Timer Warmwasser Dienstag von (4)', 'set_463' => 'Timer Warmwasser Dienstag bis (4)', 'set_466' => 'Timer Warmwasser Mittwoch von (1)', 'set_467' => 'Timer Warmwasser Mittwoch bis (1)', 
				'set_468' => 'Timer Warmwasser Mittwoch von (2)', 'set_469' => 'Timer Warmwasser Mittwoch bis (2)', 'set_470' => 'Timer Warmwasser Mittwoch von (3)', 'set_471' => 'Timer Warmwasser Mittwoch bis (3)', 'set_472' => 'Timer Warmwasser Mittwoch von (4)', 'set_473' => 'Timer Warmwasser Mittwoch bis (4)',
                'set_476' => 'Timer Warmwasser Donnerstag von (1)', 'set_477' => 'Timer Warmwasser Donnerstag bis (1)', 'set_478' => 'Timer Warmwasser Donnerstag von (2)', 'set_479' => 'Timer Warmwasser Donnerstag bis (2)', 'set_480' => 'Timer Warmwasser Donnerstag von (3)',
                'set_481' => 'Timer Warmwasser Donnerstag bis (3)', 'set_482' => 'Timer Warmwasser Donnerstag von (4)', 'set_483' => 'Timer Warmwasser Donnerstag bis (4)', 'set_486' => 'Timer Warmwasser Freitag von (1)', 'set_487' => 'Timer Warmwasser Freitag bis (1)', 
				'set_488' => 'Timer Warmwasser Freitag von (2)', 'set_489' => 'Timer Warmwasser Freitag bis (2)', 'set_490' => 'Timer Warmwasser Freitag von (3)', 'set_491' => 'Timer Warmwasser Freitag bis (3)', 'set_492' => 'Timer Warmwasser Freitag von (4)', 'set_493' => 'Timer Warmwasser Freitag bis (4)',
                'set_496' => 'Timer Warmwasser Samstag von (1)', 'set_497' => 'Timer Warmwasser Samstag bis (1)', 'set_498' => 'Timer Warmwasser Samstag von (2)', 'set_499' => 'Timer Warmwasser Samstag bis (2)', 'set_500' => 'Timer Warmwasser Samstag von (3)',
                'set_501' => 'Timer Warmwasser Samstag bis (3)', 'set_502' => 'Timer Warmwasser Samstag von (4)', 'set_503' => 'Timer Warmwasser Samstag bis (4)'
                ];
            }
            elseif ($bw_timerDayVisible === 3) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_442', 'set_443', 'set_444', 'set_445', 'set_452', 'set_453', 'set_454', 'set_455', 'set_462', 'set_463', 'set_464', 'set_465', 
                    'set_472', 'set_473', 'set_474', 'set_475', 'set_482', 'set_483', 'set_484', 'set_485', 'set_492', 'set_493', 'set_494', 'set_495', 
                    'set_502', 'set_503', 'set_504', 'set_505'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_436' => 'Timer Warmwasser Sonntag von (1)', 'set_437' => 'Timer Warmwasser Sonntag bis (1)', 'set_438' => 'Timer Warmwasser Sonntag von (2)', 'set_439' => 'Timer Warmwasser Sonntag bis (2)', 'set_440' => 'Timer Warmwasser Sonntag von (3)',
                'set_441' => 'Timer Warmwasser Sonntag bis (3)', 'set_446' => 'Timer Warmwasser Montag von (1)', 'set_447' => 'Timer Warmwasser Montag bis (1)', 'set_448' => 'Timer Warmwasser Montag von (2)', 'set_449' => 'Timer Warmwasser Montag bis (2)', 
				'set_450' => 'Timer Warmwasser Montag von (3)', 'set_451' => 'Timer Warmwasser Montag bis (3)', 'set_456' => 'Timer Warmwasser Dienstag von (1)', 'set_457' => 'Timer Warmwasser Dienstag bis (1)', 'set_458' => 'Timer Warmwasser Dienstag von (2)', 
				'set_459' => 'Timer Warmwasser Dienstag bis (2)', 'set_460' => 'Timer Warmwasser Dienstag von (3)', 'set_461' => 'Timer Warmwasser Dienstag bis (3)', 'set_466' => 'Timer Warmwasser Mittwoch von (1)', 'set_467' => 'Timer Warmwasser Mittwoch bis (1)', 
				'set_468' => 'Timer Warmwasser Mittwoch von (2)', 'set_469' => 'Timer Warmwasser Mittwoch bis (2)', 'set_470' => 'Timer Warmwasser Mittwoch von (3)', 'set_471' => 'Timer Warmwasser Mittwoch bis (3)', 'set_476' => 'Timer Warmwasser Donnerstag von (1)', 
				'set_477' => 'Timer Warmwasser Donnerstag bis (1)', 'set_478' => 'Timer Warmwasser Donnerstag von (2)', 'set_479' => 'Timer Warmwasser Donnerstag bis (2)', 'set_480' => 'Timer Warmwasser Donnerstag von (3)', 'set_481' => 'Timer Warmwasser Donnerstag bis (3)', 
				'set_486' => 'Timer Warmwasser Freitag von (1)', 'set_487' => 'Timer Warmwasser Freitag bis (1)', 'set_488' => 'Timer Warmwasser Freitag von (2)', 'set_489' => 'Timer Warmwasser Freitag bis (2)', 'set_490' => 'Timer Warmwasser Freitag von (3)', 'set_491' => 'Timer Warmwasser Freitag bis (3)',
                'set_496' => 'Timer Warmwasser Samstag von (1)', 'set_497' => 'Timer Warmwasser Samstag bis (1)', 'set_498' => 'Timer Warmwasser Samstag von (2)', 'set_499' => 'Timer Warmwasser Samstag bis (2)', 'set_500' => 'Timer Warmwasser Samstag von (3)', 'set_501' => 'Timer Warmwasser Samstag bis (3)'
                ];
            }
			elseif ($bw_timerDayVisible === 2) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_440', 'set_441', 'set_442', 'set_443', 'set_444', 'set_445', 'set_450', 
                    'set_451', 'set_452', 'set_453', 'set_454', 'set_455', 'set_460', 'set_461', 'set_462', 'set_463', 'set_464', 'set_465', 
                    'set_470', 'set_471', 'set_472', 'set_473', 'set_474', 'set_475', 'set_480', 
                    'set_481', 'set_482', 'set_483', 'set_484', 'set_485', 'set_490', 'set_491', 'set_492', 'set_493', 'set_494', 'set_495', 
                    'set_500', 'set_501', 'set_502', 'set_503', 'set_504', 'set_505'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_436' => 'Timer Warmwasser Sonntag von (1)', 'set_437' => 'Timer Warmwasser Sonntag bis (1)', 'set_438' => 'Timer Warmwasser Sonntag von (2)', 'set_439' => 'Timer Warmwasser Sonntag bis (2)', 'set_446' => 'Timer Warmwasser Montag von (1)', 
				'set_447' => 'Timer Warmwasser Montag bis (1)', 'set_448' => 'Timer Warmwasser Montag von (2)', 'set_449' => 'Timer Warmwasser Montag bis (2)', 'set_456' => 'Timer Warmwasser Dienstag von (1)', 'set_457' => 'Timer Warmwasser Dienstag bis (1)', 
				'set_458' => 'Timer Warmwasser Dienstag von (2)', 'set_459' => 'Timer Warmwasser Dienstag bis (2)', 'set_466' => 'Timer Warmwasser Mittwoch von (1)', 'set_467' => 'Timer Warmwasser Mittwoch bis (1)', 'set_468' => 'Timer Warmwasser Mittwoch von (2)', 
				'set_469' => 'Timer Warmwasser Mittwoch bis (2)', 'set_476' => 'Timer Warmwasser Donnerstag von (1)', 'set_477' => 'Timer Warmwasser Donnerstag bis (1)', 'set_478' => 'Timer Warmwasser Donnerstag von (2)', 'set_479' => 'Timer Warmwasser Donnerstag bis (2)',
				'set_486' => 'Timer Warmwasser Freitag von (1)', 'set_487' => 'Timer Warmwasser Freitag bis (1)', 'set_488' => 'Timer Warmwasser Freitag von (2)', 'set_489' => 'Timer Warmwasser Freitag bis (2)', 'set_496' => 'Timer Warmwasser Samstag von (1)', 
				'set_497' => 'Timer Warmwasser Samstag bis (1)', 'set_498' => 'Timer Warmwasser Samstag von (2)', 'set_499' => 'Timer Warmwasser Samstag bis (2)'
                ];
            }
            elseif ($bw_timerDayVisible === 1) 
            {
                {
                    $ids = //abgewählte Timer löschen
                    [
                    'set_438', 'set_439', 'set_440', 'set_441', 'set_442', 'set_443', 'set_444', 'set_445', 'set_448', 'set_449', 'set_450', 
                    'set_451', 'set_452', 'set_453', 'set_454', 'set_455', 'set_458', 'set_459', 'set_460', 'set_461', 'set_462', 'set_463', 'set_464', 'set_465', 
                    'set_468', 'set_469', 'set_470', 'set_471', 'set_472', 'set_473', 'set_474', 'set_475', 'set_478', 'set_479', 'set_480', 
                    'set_481', 'set_482', 'set_483', 'set_484', 'set_485', 'set_488', 'set_489', 'set_490', 'set_491', 'set_492', 'set_493', 'set_494', 'set_495', 
                    'set_498', 'set_499', 'set_500', 'set_501', 'set_502', 'set_503', 'set_504', 'set_505'
                    ];
                    
                    foreach ($ids as $id) 
                    {
                        $this->UnregisterVariable($id);
                    }
                }
                $ids = 
                [
                'set_436' => 'Timer Warmwasser Sonntag von (1)', 'set_437' => 'Timer Warmwasser Sonntag bis (1)', 'set_446' => 'Timer Warmwasser Montag von (1)', 'set_447' => 'Timer Warmwasser Montag bis (1)', 'set_456' => 'Timer Warmwasser Dienstag von (1)', 'set_457' => 'Timer Warmwasser Dienstag bis (1)', 
				'set_466' => 'Timer Warmwasser Mittwoch von (1)', 'set_467' => 'Timer Warmwasser Mittwoch bis (1)', 'set_476' => 'Timer Warmwasser Donnerstag von (1)', 'set_477' => 'Timer Warmwasser Donnerstag bis (1)', 'set_486' => 'Timer Warmwasser Freitag von (1)', 
				'set_487' => 'Timer Warmwasser Freitag bis (1)', 'set_496' => 'Timer Warmwasser Samstag von (1)', 'set_497' => 'Timer Warmwasser Samstag bis (1)'
				];
            }
            
            $position = -130; //ab dieser Position im Objektbaum einordnen

            foreach ($ids as $id => $name) 
            {
                $this->RegisterNativeControlVariable($id, $name, $position++);
                $this->EnableAction($id);
            }
        } 
        if ($bw_timerDayVisible === 0) //alle Timer löschen wenn Option deaktiviert
        {
            $ids = 
			[
			'set_436', 'set_437', 'set_438', 'set_439', 'set_440', 'set_441', 'set_442', 'set_443', 'set_444', 'set_445', 'set_446', 'set_447', 'set_448', 'set_449', 'set_450', 
            'set_451', 'set_452', 'set_453', 'set_454', 'set_455', 'set_456', 'set_457', 'set_458', 'set_459', 'set_460', 'set_461', 'set_462', 'set_463', 'set_464', 'set_465', 
            'set_466', 'set_467', 'set_468', 'set_469', 'set_470', 'set_471', 'set_472', 'set_473', 'set_474', 'set_475', 'set_476', 'set_477', 'set_478', 'set_479', 'set_480', 
            'set_481', 'set_482', 'set_483', 'set_484', 'set_485', 'set_486', 'set_487', 'set_488', 'set_489', 'set_490', 'set_491', 'set_492', 'set_493', 'set_494', 'set_495', 
            'set_496', 'set_497', 'set_498', 'set_499', 'set_500', 'set_501', 'set_502', 'set_503', 'set_504', 'set_505'
			];
            
            foreach ($ids as $id) 
            {
                $this->UnregisterVariable($id);
            }
        }
        // Rebind after configuration-created values (including COP/JAZ) exist.
        $this->SyncSHIControlVariables(true);
        if ($this->DeviceAddressConfigured()) {
            $this->Update();
            $this->SetTimerInterval('UpdateTimer', $this->ReadPropertyInteger('UpdateInterval') * 1000);
        } else {
            $this->RefreshDerivedMeasurements();
        }
        $this->RefreshVisualization(true);
    }

    public function RequestAction(string $Ident, mixed $Value): void 
    {
        if ($Ident === 'ControllerDisplay') {
            $this->HandleDisplayAction($Value);
            return;
        }
        if ($Ident === 'SetHeaterSwitch') {
            $this->HandleHeaterSwitchAction($Value);
            return;
        }
        if (in_array($Ident, ['SetControlMode', 'SetNumericControl', 'SetBinaryControl'], true)) {
            $this->HandleVisualizationAction($Ident, $Value);
            return;
        }
        if($this->IsRetainedLegacySHIControl($Ident)) throw new RuntimeException('Diese bisherige Testvariable wird als inaktive Java-Variable erhalten. Für SHI bitte die eigene SHI-Steuervariable verwenden.');
        if ($this->UsesModbusWrite($Ident) || str_starts_with($Ident, 'SHI_')) {
            $this->HandleSHIAction($Ident, $Value);
            return;
        }

            if (!$this->ReadPropertyBoolean('InstanceStatus')) {
                $message = 'Aktion nicht möglich: Die Instanz ist deaktiviert.';
                $this->SendDebug('RequestAction', $message, 0);
                echo $message;
                return;
            }

        if (str_starts_with($Ident, 'set_'))
        {
            // Funktionen aufrufen
            if ($this->setParameter($Ident, $Value)) {
                $this->getParameter($Ident);
            }
            $this->SendDebug("Parameter $Ident", "Folgender Wert wird an die Funktion setParameter gesendet: $Value", 0);
        }
        // Weitere spezifische Werte wie 'Mode_Heizung', 'Mode_Kuehlung' usw.
        elseif (in_array($Ident, ['Mode_Heizung', 'Mode_Kuehlung', 'Mode_WW', 'Mode_Schwimmbad', 'Anpassung_WW', 'Anpassung_Temp', 'Anpassung_RBE'])) 
        {
            // Funktionen aufrufen
            if ($this->setParameter($Ident, $Value)) {
                $this->getParameter($Ident);
            }
            $this->SendDebug("Parameter $Ident", "Folgender Wert wird an die Funktion setParameter gesendet: $Value", 0);
        }
    }

    public function GetConfigurationForm(): string
    {
        return $this->RunWithInstanceInterface(fn() => $this->BuildConfigurationForm(), 'Konfigurationsformular',
            '{"elements":[{"type":"Label","caption":"Die Modulinstanz ist derzeit nicht verfügbar."}]}');
    }

    private function BuildConfigurationForm(): string
    {
        $invalid = $this->InvalidSelectionProperty();
        if ($invalid !== null) {
            return json_encode(['elements' => [['type'=>'Label', 'caption'=>'Ungültige Auswahlliste ' . $invalid
                . '. Zum Schutz bestehender Variablen bitte die gesicherte Konfiguration wiederherstellen.']],
                'status'=>[['code'=>205,'icon'=>'error','caption'=>'Ungültige Auswahlliste']]], JSON_THROW_ON_ERROR);
        }
        $controlCaptions = $this->TimerControlWriteCaptions();
        // Namen und IDs kommen direkt aus der zentralen ID-Konfiguration
        // am Schluss dieser module.php. Eine separate Java-Datensatzdatei ist
        // dafür nicht mehr erforderlich.
        $dataset = [];
        foreach (self::DATA_POINT_CONFIG as $id => $config) {
            $dataset[(int)$id] = (string)($config['label'] ?? $config['name'] ?? ('ID_' . $id));
        }

        $saved = json_decode($this->ReadPropertyString('IDListe'), true);
        if (!is_array($saved)) {
            $saved = [];
        }

        $enabledMap = [];
        foreach ($saved as $row) {
            if (is_array($row) && isset($row['id'])) {
                $id = (int)$row['id'];
                $enabledMap[$id] = (bool)($row['enabled'] ?? false);
                if ($id > 0 && !isset($dataset[$id])) {
                    $dataset[$id] = 'ID_' . $id;
                }
            }
        }

        $values = [];
        foreach ($dataset as $id => $name) {
            $id = (int)$id;

            // IDs 0–10 ausblenden
            if ($id >= 0 && $id <= 9) {
                continue;
            }

            $values[] = [
                'enabled' => $enabledMap[$id] ?? false,
                'id'      => $id,
                'name'    => (string)$name
            ];
        }

        usort($values, fn($a, $b) => ($a['id'] <=> $b['id']));

        $timerOptions = [
            ['caption' => 'deaktiviert', 'value' => 0],
            ['caption' => '1 Zeitfenster', 'value' => 1],
            ['caption' => '2 Zeitfenster', 'value' => 2],
            ['caption' => '3 Zeitfenster', 'value' => 3],
            ['caption' => '4 Zeitfenster', 'value' => 4],
            ['caption' => '5 Zeitfenster', 'value' => 5]
        ];

        $form = [
            'elements' => [
                [
                    'type'    => 'CheckBox',
                    'name'    => 'InstanceStatus',
                    'caption' => 'Modul aktiv'
                ],
                [
                    'name'    => 'IPAddress',
                    'type'    => 'ValidationTextBox',
                    'caption' => 'IP-Address'
                ],
                [
                    'name'    => 'Port',
                    'type'    => 'NumberSpinner',
                    'caption' => 'Port (8888 oder 8889)'
                ],
                [
                    'name'    => 'UpdateInterval',
                    'type'    => 'IntervalBox',
                    'caption' => 'Sekunden'
                ],

                [
                    'type'    => 'ExpansionPanel',
                    'caption' => 'Timer / Zusatzfunktionen',
                    'items'   => [
                        [
                        'type'    => 'CheckBox',
                        'name'    => 'HeizungVisible',
                            'caption' => $controlCaptions['HeizungVisible']
                        ],
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'WarmwasserVisible',
                            'caption' => $controlCaptions['WarmwasserVisible']
                        ],
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'SchwimmbadVisible',
                            'caption' => $controlCaptions['SchwimmbadVisible']
                        ],
                        [
                        'type'    => 'CheckBox',
                        'name'    => 'KuehlungVisible',
                        'caption' => $controlCaptions['KuehlungVisible']
                        ],
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'TempsetVisible',
                            'caption' => $controlCaptions['TempsetVisible']
                        ],
                        [
                        'type'    => 'CheckBox',
                        'name'    => 'WWsetVisible',
                        'caption' => $controlCaptions['WWsetVisible']
                        ],
                        [
                            'type'    => 'CheckBox',
                            'name'    => 'RBEsetVisible',
                            'caption' => $controlCaptions['RBEsetVisible']
                        ],
                        [
                            'type'    => 'Select',
                            'name'    => 'HZ_TimerWeekVisible',
                            'caption' => 'Timer Woche Heizung',
                            'options' => array_slice($timerOptions, 0, 4)
                        ],
                        [
                            'type'    => 'Select',
                            'name'    => 'HZ_TimerWeekendVisible',
                            'caption' => 'Timer Mo-Fr/Sa+So Heizung',
                            'options' => array_slice($timerOptions, 0, 4)
                        ],
                        [
                            'type'    => 'Select',
                            'name'    => 'HZ_TimerDayVisible',
                            'caption' => 'Timer Tage Heizung',
                            'options' => array_slice($timerOptions, 0, 4)
                        ],
                        [
                            'type'    => 'Select',
                            'name'    => 'BW_TimerWeekVisible',
                            'caption' => 'Timer Woche Warmwasser',
                            'options' => $timerOptions
                        ],
                        [
                            'type'    => 'Select',
                            'name'    => 'BW_TimerWeekendVisible',
                            'caption' => 'Timer Mo-Fr/Sa+So Warmwasser',
                            'options' => $timerOptions
                        ],
                        [
                            'type'    => 'Select',
                            'name'    => 'BW_TimerDayVisible',
                            'caption' => 'Timer Tage Warmwasser',
                            'options' => $timerOptions
                        ],
                        [
                            'type'    => 'Label',
                            'caption' => 'JAZ & COP berechnen',
                            'bold'    => true
                        ],
                        ['type' => 'Label', 'caption' => 'COP: Wärmeleistung (ID 257) geteilt durch Eingangsleistung. JAZ: Wärmemenge geteilt durch Eingangsenergie im Messzeitraum.'],
                        [
                            'type'  => 'RowLayout',
                            'items' => [
                                [
                                    'type'    => 'SelectVariable',
                                    'name'    => 'kwin',
                                    'caption' => 'Externe Eingangsleistung für COP (leer = intern ID 268)'
                                ],
                                [
                                    'type'    => 'SelectVariable',
                                    'name'    => 'kwhin',
                                    'caption' => 'Externe Eingangsenergie in kWh (leer = intern ID 110312 + 110314)'
                                ],
                                [
                                    'type'    => 'SelectVariable',
                                    'name'    => 'kwhout',
                                    'caption' => 'Externe Wärmemenge in kWh (leer = intern ID 151 + 152)'
                                ]
                            ]
                        ],
                        [
                            'type'  => 'RowLayout',
                            'items' => [
                                [
                                    'type'    => 'CheckBox',
                                    'name'    => 'JAZAnnualReset',
                                    'caption' => 'JAZ zum Jahreswechsel automatisch zurücksetzen'
                                ],
                                [
                                    'type'    => 'Button',
                                    'label'   => 'JAZ-Berechnung zurücksetzen',
                                    'confirm' => 'JAZ wirklich zurücksetzen? Mit den nächsten gültigen Zählerständen beginnt ein neuer Messzeitraum. Archivdaten bleiben erhalten.',
                                    'onClick' => 'WPLUX_reset_jaz($id);'
                                ]
                            ]
                        ],
                        ['type' => 'Label', 'name' => 'JAZResetInfo', 'caption' => $this->JAZResetCaption()],
                        ['type' => 'Label', 'name' => 'JAZPeriodInfo', 'caption' => $this->JAZPeriodCaption()]
                    ]
                ],

                // ---- ID-Konfiguration bewusst ganz unten wie beim GoodWe-Modul
                [
                    'type'    => 'List',
                    'name'    => 'IDListe',
                    'caption' => "Überwachte ID's",
                    'rowCount' => 15,

                    'loadValuesFromConfiguration' => false,
                    'add'    => false,
                    'delete' => false,
                    'sort'   => ['column' => 'id', 'direction' => 'ascending'],

                    'columns' => [
                        [
                            'name'    => 'enabled',
                            'caption' => 'Aktiv',
                            'width'   => '70',
                            'save'    => true,
                            'edit'    => ['type' => 'CheckBox']
                        ],
                        [
                            'name'    => 'id',
                            'caption' => 'ID des Wertes',
                            'width'   => '150',
                            'save'    => true,
                            'edit'    => ['type' => 'NumberSpinner']
                        ],
                        [
                            'name'    => 'name',
                            'caption' => 'Name',
                            'width'   => 'auto',
                            'save'    => false
                        ]
                    ],

                    'values' => $values
                ],
            ],

            'actions' => [
                [
                    'type'    => 'Button',
                    'caption' => 'Jetzt aktualisieren',
                    'onClick' => 'WPLUX_Update($id);'
                ],
                [
                    "type" => "Label",
                    "caption" => "Sag danke und unterstütze den Modulentwickler:"
                ],
                [
                    "type" => "RowLayout",
                    "items" => [
                        [
                            "type" => "Image",
                            "onClick" => "echo 'https://paypal.me/mbstern';",
                           "image" => "data:image/jpeg;base64,/9j/4QAYRXhpZgAASUkqAAgAAAAAAAAAAAAAAP/sABFEdWNreQABAAQAAAA8AAD/7gAOQWRvYmUAZMAAAAAB/9sAhAAGBAQEBQQGBQUGCQYFBgkLCAYGCAsMCgoLCgoMEAwMDAwMDBAMDg8QDw4MExMUFBMTHBsbGxwfHx8fHx8fHx8fAQcHBw0MDRgQEBgaFREVGh8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx//wAARCABLAGQDAREAAhEBAxEB/8QAqwABAAICAwEBAAAAAAAAAAAAAAUGAgcDBAgJAQEBAAIDAQAAAAAAAAAAAAAAAAMEAgUGARAAAQMCAwMEDwMICwAAAAAAAgEDBAAFERIGIRMHMdEUFkFRcSKyk6PDJFSEFTZGZmEyCIGxQlKSIzODkaFigmOz00QlVRgRAAICAQIDBQYFBQAAAAAAAAABAgMREgQhMQVBUWEiE/BxgaGxBpHRQhQVwfEyUiP/2gAMAwEAAhEDEQA/AN+WWywr/CS63VDfkPmeUc5CICJKKCKCqbNlAd/qNpr1YvGHz0A6jaa9WLxh89AOo2mvVi8YfPQDqNpr1YvGHz0A6jaa9WLxh89AOo2mvVi8YfPQDqNpr1YvGHz0A6jaa9WLxh89AOo2mvVi8YfPQDqNpr1YvGHz0A6jaa9WLxh89ARnuVr3/wC4t+97o3PSui51+9jly5vvZezhQEnob4ajd1zw1oCeoBQCgFAeZtWfik1ZbtT3W3W22284MKU7GYceR4nCFk1DMSi4KbVHHYldDT0eEoJtvLRrrN7JSaSIr/1nr3/q7Z+y/wD6tS/wtXfL5GH76Xci4aC/FPFul1j2zVFtC3dKMWmrhGMiZEyXAd6B98Iqv6WZcOzVTc9HcYuUHnHYTVb1N4Zv6tIXhQCgFAV/569g85QGWhvhqN3XPDWgJ6gFAKA4LhLbhwJMxxcG4zRvGq9psVJfzVlGOWkeN4WT53SZJyZD0lxcTfMnTVe2aqS/nru0sLBz74s6XSj7SVD6rJfTR+g+6ZIAjiRKgiiY44rsSitZ44JcT6E6Nv8ADvunok2Kpd6KNPgf3wdbREISw/prkd3t5U2OMjZbHeQ3FanHkTdVi2KAUBX/AJ69g85QGWhvhqN3XPDWgJ6gFAKAp/F+6LbOGOpZaLlLoLrIL/afTcp/W5VrYw1XRXiRXvEGeElElHKAqRLsERTFVVewiJXZS5GjTXNmAWi7GSCEJ9SXYibo+aq2h9xk9zUuco/ii26T0VKalt3C6AjaMrmYjLgpKachHhyYdqrNVLzlmj6l1aMouuvjnm/yPWPBCG8zpJ19xFQZUozax7IiIhin94VrnOuTTuS7om5+2q3Hbtv9UvyRsKtMdEKAUBX/AJ69g85QGWhvhqN3XPDWgJ6gFAKA1F+KK59E4XnGQsCuE2Oxh2xFVeX/ACq2nSIZuz3JlTeSxA8waGY3l9RzDYy0Z4/auAp4VdZHmct1aeKH4tI2xpzTl11Fcfd9uESfQCdJXCyigjgiqq7eyqVjudzCmOqXI5/Z7Ke4nohz5l8snAu6HIA7zMaZjIuJtRlI3CTtZiQRHu7a1F/XYJeRNvxOg232xNyzbJKPhzNwwYMWBDZhxG0ajRwRtpseRBHYlc3ZNzk5Pi2djVXGuKjFYijnrAzFAKAr/wA9ewecoDLQ3w1G7rnhrQE9QCgFAUzidwvtnEC3QoNwmyITcJ5XwWPkXMRAod8hiXIi7Kt7TduhtpJ5IbqVNYZp7UfBCFodyO7ZnZ10dnIYPKbYkLYtqKphuhTaSr2e1XRdO6h6revTHByv3BtmowjBOXF9hduB1knx7hc50qM6wKNAw0roEGZSJSLDMicmVKq9cvjKMYpp8cnv2ztpxnOUk1wxx9vA29XOHXigFAKAUBX/AJ69g85QGWhvhqN3XPDWgNAyeKvFSdB1ZqS36lhQbTY5xsQ7e+wwrj4K4qADSqKqSoOXl5a6JbOhOEHFuUlz4mud02m0+CNl2HjvpKPpawytX3Fm3Xy5xQffiNg4eVCVUF0hBD3YuCmdM3YWtfZ06bnJVrMUyxHcR0rVzJ5njHw3eisTG7yBRJMz3czI3TyNlJyiWTMoYJ3pouK7KgexuTxp44z8CRXw7yQvOvdM2y7rYXZo+/SiuS24IiZkjbYEeYyEVEEwBfvKlY1bWc0pY8ucGN16hFvtSbNadfNfsabjaiO7xXAefVkbcTTe8JBVcSwFEXL3tdB+w27tdWh8Fzyzj/5TdxpVznHjLGnCybGd4kaSiOtxbhPCPOyCUhlEM0aNRRVAiEVRFTkwrSrpt0lmMcx+p0b6xt4NRnLEscefDwIy6a2emah0tGsEpCgXQ3XJJ7vabTRYKnfpmH7h7anq2SjXY7F5o4x737IrX9Sc7qY0vyTznh2L3+5lh1pqVrTGlLpf3W98NuYJ4WVLLnNNgBmwXDMSonJWv29XqTUe83Vk9MWzWjf4jrYPDTrZJgC3dHJbkGNZhexzutoJqSuKCKgI2aES5fs7NbB9Kl62hPy4zkr/ALtaNXaWuBxb04xpOy3vVD7Vll3ljpLFuQjkO5FxUVEQDeEmXBVXLhVaWym5yjDzKPaSq9KKcuGS02DUNk1Da2rrZZjc63vYo2+3jhiK4EioqIqKi8qKlVrKpQlpksMkjJSWUdD569g85UZkcGmSlDolSiBvZQtSFjtoqIpOIpZBxXBExKsoYys8jx8jWHCf8PVhTTrczXdl3uoCkOuE068RCLeKICELR7tccFL8tbje9TlrxVLy4KdO1WPMuJxM6R4h6Y1/q2XbNJRb/Evyf8ZOdeZaajMoK5WVA9uVBwBQRExypguFeu+qyqCc3Fx5rvGicZPCzkgLzojqx+G9+FqdBtt8W5dOhMKQkayVcRsGx3akmJMivIuxO5U1e49Td5hxjpx8P7kcq9NWHweS5aI4d6kj6KvmpLuBzteapj/vd4oi40w5gIspjlQVyd8SdwexUM93X68IrhVBkW5oslt54WbJL6lt0hwv0/CtsCVcbeJXoAE3ycMjQXeX7mZW1y9yot51SyUpKMvJ/T6kHT+iUwhGU4/9O33/AEKzE01re3WO+WIbA1MdnOOGt2J1vExPBO9QlzKX6Q4qmC1fnuaJ2Qs1uOn9OGauGz3VdVlXpqTlnzZXt7iW01o++QdR2WTIiKMS0Wnd5s4LjKczEYIiLjji6u3kqtut5XKqaT805/L2Rc2XT7YX1uS8sK/D/J5z9SF11B4q604XJa5tjbg3i43NtqVEYdBRagNkh70yJxUVVIU2Cv5Kh28qKrtSlmKj8zdWKc4YxxyQnEfgA63EusvS7DlxuF7ksNNxl3bbUCNsKQYKRJmU1aBFXlw2VNtepZaU+CivxfYYW7b/AF7Tk1fw51fbeIQXq2QblcbMlsj26CdlnNQpUbo4CCtkryLi2WVS2duvKN1XKrS3FS1NvUspns6ZKWVnGOw2bwp0m3pjR0eAkJ23OvOuypEJ+QMtxs3S5CeAQElyiOOCcta7eXepZnOfhgsUw0xwd/569g85VUlMtDfDUb7Ccx/bWgJ6gFAdO42a0XJWVuMJiYsY95H6Q0Du7P8AWDOi5V+1KzjZKPJ4PHFPmdysD0UAoBQCgFAKAUBX8U69YY7egcn8ygIeLj0iZuen/wAc83unDo2P879L9bLsoDs+k/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAiv3fvf/db/P8A4nvT+H4nd0B//9k="
                        ],
                        [
                            "type" => "Label",
                            "caption" => ""
                        ]
                    ]
                ]
            ]
        ];

        return json_encode($this->SimplifyConfigurationForm($this->AddVisualizationForm($this->AddWebEEVForm($this->AddModbusForm($form)))));
    }

    public function Update(): void
    {
        $this->RunWithInstanceInterface(fn() => $this->UpdateInstance());
    }

    private function RunWithInstanceInterface(callable $callback, ?string $operation = null, mixed $fallback = null): mixed
    {
        if (!IPS_InstanceExists($this->InstanceID)) return $fallback;
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous): bool {
            if ((error_reporting() & $severity) && (str_contains($message, 'InstanceInterface is not available')
                || str_contains($message, 'InstanceInterface is not a PHP module'))) {
                throw new LuxtronikInstanceUnavailable($message);
            }
            return $previous !== null ? (bool)$previous($severity, $message, $file, $line) : false;
        });
        try {
            return $callback();
        } catch (LuxtronikInstanceUnavailable $error) {
            // Pending timer and variable callbacks can outlive the PHP interface during reload.
            if ($operation !== null) {
                IPS_LogMessage('Luxtronik ' . $this->InstanceID, $operation . ' abgebrochen: Instanzschnittstelle nicht verfügbar.');
            }
            return $fallback;
        } finally {
            restore_error_handler();
        }
    }

    private function UpdateInstance(): void
    {
        if (!$this->ReadPropertyBoolean('InstanceStatus') || !$this->DeviceAddressConfigured()) {
            return;
        }

        if ($this->InvalidSelectionProperty() !== null) return;

        // Namen der Variablen direkt aus der zentralen ID-Konfiguration laden.
        $java_dataset = [];
        foreach (self::DATA_POINT_CONFIG as $id => $config) {
            $java_dataset[(int)$id] = (string)($config['name'] ?? ('ID_' . $id));
        }

        // ID-Liste lesen (List-Property mit: enabled + id)
        $idListe = json_decode($this->ReadPropertyString('IDListe'), true);
        if (!is_array($idListe)) {
            $idListe = [];
        }

        // Enabled-IDs als Map für schnellen Lookup
        $enabledIds = [];
        foreach ($idListe as $row) {
            $id = (int)($row['id'] ?? 0);
            $enabled = (bool)($row['enabled'] ?? false);

            if ($id > 0 && $enabled) {
                $enabledIds[$id] = true;
            }
        }

        $daten_raw = $this->ReadData(3004);
        if ($daten_raw === null) {
            $source=$this->VisualizationSourceKey();
            $previous=json_decode($this->GetBuffer('JavaAvailability'),true)??[];
            $knownCount=($previous['source']??'')===$source
                ?($previous['lastSuccessfulCount']??(empty($previous['failed'])?($previous['count']??null):null)):null;
            $this->SetBuffer('JavaAvailability',json_encode(['source'=>$source,'count'=>0,'failed'=>true,'lastSuccessfulCount'=>$knownCount],JSON_THROW_ON_ERROR));
            $this->SetBuffer('ControlSources','');
            $this->UpdateMeasurementSupplements();
            $this->RefreshControlValues();
            $this->RefreshVisualization();
            return;
        }
        $this->SetBuffer('JavaAvailability',json_encode(['source'=>$this->VisualizationSourceKey(),'count'=>count($daten_raw),'lastSuccessfulCount'=>count($daten_raw)],JSON_THROW_ON_ERROR));
        $this->RememberJavaFirmware($daten_raw);
        $JavaWerte = count($daten_raw);
        $graphicPoints = $this->HybridMeasurementIDs();
        $graphicValues = [];

        // Alle Werte einmal durchgehen
        for ($i = 0; $i < $JavaWerte; ++$i) {

            // Cache measurements for HTML-SDK without registering Symcon objects.
            if (isset($graphicPoints[$i])) {
                $graphicValues[$i] = $this->convertValueBasedOnID($daten_raw[$i], $i);
            }

            if (isset($enabledIds[$i]) || isset($graphicPoints[$i])) {
                $this->SendDebug('Java gelesen', ($java_dataset[$i] ?? ('ID_' . $i)) . ": 3004, ID $i", 0);
            }
        }

        $this->StoreVisualizationPoints($graphicValues);

        /*
         * Sollwerte / Betriebsarten ebenfalls zyklisch von der Luxtronik
         * einlesen. Damit werden Änderungen, die direkt an der Luxtronik
         * vorgenommen wurden, auch in IP-Symcon übernommen.
         *
         * Wichtig: Eine einzige 3003-Abfrage pro Update-Zyklus, nicht eine
         * neue Socket-Verbindung je Sollwert.
         */
        $this->UpdateMeasurementSupplements();
        $this->RefreshControlValues();
        $this->RefreshVisualization();
    }

    /** Eine vollständige Antwort lesen, bevor Modulvariablen verändert werden. */
    private function ReadData(int $command): ?array
    {
        return $this->Exchange($command, [0]);
    }

    /** Zeitgrenze gilt für die gesamte Verbindung, auch bei langsamen Teilantworten. */
    private function Exchange(int $command, array $arguments): ?array
    {
        if(!$this->DeviceAddressConfigured()) return null;
        $socket = null;
        try {
            $socket = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
            if ($socket === false) {
                throw new RuntimeException('Socket konnte nicht erstellt werden.');
            }
            $deadline = microtime(true) + self::SOCKET_TIMEOUT;
            if (!@socket_set_nonblock($socket)) {
                throw new RuntimeException('Socket konnte nicht auf nichtblockierend gestellt werden.');
            }
            $ip = $this->ReadPropertyString('IPAddress');
            $port = $this->ReadPropertyInteger('Port');
            if (!@socket_connect($socket, $ip, $port)) {
                $error = socket_last_error($socket);
                if (!in_array($error, [SOCKET_EINPROGRESS, SOCKET_EALREADY, SOCKET_EWOULDBLOCK], true)) {
                    throw new RuntimeException('Verbindung fehlgeschlagen: ' . socket_strerror($error));
                }
                $this->WaitForSocket($socket, false, $deadline);
                $error = @socket_get_option($socket, SOL_SOCKET, SO_ERROR);
                if ($error === false) {
                    throw new RuntimeException('Verbindungsstatus konnte nicht gelesen werden.');
                }
                if ($error !== 0) {
                    throw new RuntimeException('Verbindung fehlgeschlagen: ' . socket_strerror((int)$error));
                }
            }

            $request = pack('N*', $command, ...$arguments);
            while ($request !== '') {
                $this->WaitForSocket($socket, false, $deadline);
                $written = @socket_write($socket, $request);
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Anfrage konnte nicht vollständig gesendet werden.');
                }
                $request = substr($request, $written);
            }

            $header = array_values(unpack('N*', $this->ReadSocketBytes($socket, $command === 3004 ? 12 : 8, $deadline)));
            if ($header[0] !== $command) {
                throw new RuntimeException('Unerwartetes Antwortkommando: ' . $header[0]);
            }
            if ($command === 3002) {
                return [$header[1]];
            }
            $count = $header[$command === 3004 ? 2 : 1];
            if ($count > self::MAX_RESPONSE_VALUES) {
                throw new RuntimeException('Ungültige Anzahl von Antwortwerten: ' . $count);
            }
            if ($count === 0) {
                return [];
            }
            return array_values(unpack('N*', $this->ReadSocketBytes($socket, $count * 4, $deadline)));
        } catch (RuntimeException | ValueError $error) {
            $message = "Kommando $command: " . $error->getMessage();
            $this->SendDebug('Socketverbindung', $message, 0);
            if (!in_array($command, [3003, 3004], true)) {
                $this->LogMessage($message, KL_ERROR);
            }
            return null;
        } finally {
            if ($socket instanceof Socket) {
                socket_close($socket);
            }
        }
    }

    private function WaitForSocket(Socket $socket, bool $read, float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('Zeitüberschreitung bei der Socket-Abfrage.');
        }
        $seconds = (int)$remaining;
        $microseconds = (int)(($remaining - $seconds) * 1000000);
        $readSockets = $read ? [$socket] : [];
        $writeSockets = $read ? [] : [$socket];
        $exceptSockets = [];
        $ready = @socket_select($readSockets, $writeSockets, $exceptSockets, $seconds, $microseconds);
        if ($ready === false) {
            throw new RuntimeException('Socket-Abfrage fehlgeschlagen.');
        }
        if ($ready === 0) {
            throw new RuntimeException('Zeitüberschreitung bei der Socket-Abfrage.');
        }
    }

    private function ReadSocketBytes(Socket $socket, int $length, float $deadline): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $this->WaitForSocket($socket, true, $deadline);
            $received = @socket_recv($socket, $buffer, $length - strlen($data), 0);
            if ($received === false || $received === 0) {
                throw new RuntimeException('Antwort ist unvollständig oder die Verbindung wurde unterbrochen.');
            }
            $data .= $buffer;
        }
        return $data;
    }

    private function GetDataPointConfig(int $id): array
    {
        return self::DATA_POINT_CONFIG[$id] ?? [
            'name'       => 'ID_' . $id,
            'type'       => 'string',
            'profile'    => '',
            'conversion' => 'factor',
            'factor'     => 1.0,
            'decimals'   => 1
        ];
    }

    private function convertValueBasedOnID($value, $id)
    {
        $config = $this->GetDataPointConfig((int)$id);
        $conversion = (string)$config['conversion'];

        switch ($conversion) {
            case 'minus_correction':
                /*
                 * Luxtronik-Minuskorrektur:
                 * als unsigned 32-bit empfangene negative Werte zuerst
                 * wieder in den vorzeichenbehafteten Wert zurückwandeln.
                 *
                 * Die eigentliche Skalierung kommt danach sauber aus
                 * 'factor' in der zentralen ID-Konfiguration.
                 */
                if ($value > 2147483647) {
                    $value -= 4294967296;
                }

                $factor = (float)($config['factor'] ?? 1.0);
                $decimals = (int)($config['decimals'] ?? 1);

                return round($value * $factor, $decimals);

            case 'duration':
                $time = (int)$value;
                $hours = (int)floor($time / 3600);
                $time -= $hours * 3600;
                $minutes = (int)floor($time / 60);

                return "{$hours}h {$minutes}m";

            case 'hours':
                return (int)floor(((int)$value) / 3600);

            case 'ascii':
                return chr((int)$value);

            case 'ip':
                return long2ip((int)$value);

            case 'factor':
            default:
                $factor = (float)($config['factor'] ?? 1.0);
                $decimals = (int)($config['decimals'] ?? 1);

                return round($value * $factor, $decimals);
        }
    }

    private function CreateOrUpdateVariable(string $ident, mixed $value, int $id): void
    {
        $config = $this->GetDataPointConfig($id);
        $type = $this->EnsureJavaMeasurementVariable($ident, $id, $config);

        /*
         * Vor dem Vergleich auf die in der zentralen ID-Konfiguration
         * vorgegebene Genauigkeit runden. Dadurch ändern versteckte
         * Nachkommastellen (z.B. Hochdruck 12.341 -> 12.344) nicht mehr
         * den Aktualisierungszeitpunkt, solange sichtbar 12.3 bleibt.
         */
        if ($type === 'float') {
            $value = round((float)$value, (int)$config['decimals']);
        }

        // Nur bei einer tatsächlichen Wertänderung nach IP-Symcon schreiben.
        if ($this->SetValueIfChanged($ident, $value)) {
            $this->SendDebug(
                'Variable aktualisiert',
                "ID: $id, Ident: $ident, neuer Wert: $value",
                0
            );
        }
    }

    /**
     * Schreibt einen Wert nur dann in eine Modulvariable, wenn er sich
     * gegenüber dem aktuell in IP-Symcon gespeicherten Wert geändert hat.
     *
     * Dadurch bleibt VariableUpdated unverändert, solange von der Luxtronik
     * lediglich derselbe Wert erneut geliefert wird.
     */
    private function SetValueIfChanged(string $ident, mixed $value): bool
    {
        $variableID = @$this->GetIDForIdent($ident);

        if ($variableID === false || !IPS_VariableExists($variableID)) {
            return false;
        }

        $variable = IPS_GetVariable($variableID);

        // Den neuen Wert passend zum tatsächlichen Variablentyp vergleichen.
        switch ((int)$variable['VariableType']) {
            case VARIABLETYPE_BOOLEAN:
                $newValue = (bool)$value;
                break;

            case VARIABLETYPE_INTEGER:
                $newValue = (int)$value;
                break;

            case VARIABLETYPE_FLOAT:
                $newValue = (float)$value;
                break;

            case VARIABLETYPE_STRING:
            default:
                $newValue = (string)$value;
                break;
        }

        $oldValue = GetValue($variableID);

        if ($oldValue === $newValue) {
            return false;
        }

        // Nur bei tatsächlicher Wertänderung aktualisieren.
        $this->SetValue($ident, $newValue);
        return true;
    }

    private function DeleteVariableIfExists($ident)
    {
        $variableID = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($variableID !== false) 
        {
            // Variable löschen
            $this->UnregisterVariable($ident);
            
            // Debug-Ausgabe
            $this->SendDebug("Variable gelöscht", "Variable wurde gelöscht da die ID nicht mehr in der ID-Liste vorhanden ist - Variablen-ID: ".$variableID."  Name: ".$ident."", 0);       
        }
    }

    /**
     * Liest Parameter intern mit einer 3003-Abfrage pro Zyklus, unabhängig
     * von Variablen. Warmwasser verwendet die wirksame Rückmeldung aus ID 18.
     */
    private function RefreshControlValues(): void
    {
        // Always cache the controller feedback, independently of optional variables.
        $targets = [
            'Mode_Heizung'=>['index'=>3,'conversion'=>'raw','visible'=>'HeizungVisible'],
            'Mode_WW'=>['index'=>4,'conversion'=>'raw','visible'=>'WarmwasserVisible'],
            'Mode_Kuehlung'=>['index'=>108,'conversion'=>'raw','visible'=>'KuehlungVisible'],
            'Mode_Schwimmbad'=>['index'=>119,'conversion'=>'raw','visible'=>'SchwimmbadVisible'],
            'Anpassung_Temp'=>['index'=>1,'conversion'=>'minus_correction','visible'=>'TempsetVisible'],
            'Anpassung_RBE'=>['index'=>1148,'conversion'=>'tenth','visible'=>'RBEsetVisible']
        ];
        $source=$this->VisualizationSourceKey();
        $controlSources=['source'=>$source,'updatedAt'=>time(),'idents'=>[],'values'=>[],'sources'=>[]];
        $water=$this->GetHybridVisualizationPoint('Warmwasser_Soll_Temperatur');
        if($water!==null) {
            $controlSources['idents']['Anpassung_WW']=true;
            $controlSources['values']['Anpassung_WW']=$water['value'];
            $controlSources['sources']['Anpassung_WW']=$water['source'];
            if($this->SharedNumericControlEnabled('Anpassung_WW')) $this->SetValueIfChanged('Anpassung_WW',$water['value']);
        }
        $this->SetBuffer('ControlSources',json_encode($controlSources,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        $datenRaw=$this->ReadData(3003);
        if($datenRaw===null || $source!==$this->VisualizationSourceKey()) return;
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $child) {
            if (!IPS_VariableExists($child)) continue;
            $ident = IPS_GetObject($child)['ObjectIdent'];
            $index = $this->ScheduleIndex($ident);
            if ($index !== null && isset($datenRaw[$index])) {
                $this->SetValueIfChanged($ident, $datenRaw[$index] - 3600);
            }
        }
        foreach($targets as $ident=>$target) {
            $index=$target['index'];
            if(!array_key_exists($index,$datenRaw)) continue;
            $value=$datenRaw[$index];
            if($target['conversion']==='minus_correction' && $value>2147483647) $value-=4294967296;
            if($target['conversion']!=='raw') $value*=0.1;
            $controlSources['idents'][$ident]=true;
            $controlSources['values'][$ident]=$value;
            $controlSources['sources'][$ident]='Java';
            if($this->ReadPropertyBoolean($target['visible']) && $this->SetValueIfChanged($ident,$value))
                $this->SendDebug('Sollwerte empfangen',$ident.' wurde von der Luxtronik übernommen: '.$value,0);
        }
        $this->SetBuffer('ControlSources',json_encode($controlSources,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }

    private function InternalControlReading(string $ident): ?array
    {
        $cache=json_decode($this->GetBuffer('ControlSources'),true)??[];
        if(($cache['source']??'')!==$this->VisualizationSourceKey() || !array_key_exists($ident,$cache['values']??[])) return null;
        $value=$cache['values'][$ident];
        $unit=str_starts_with($ident,'Anpassung_')?'°C':'';
        $id=@$this->GetIDForIdent($ident);
        $id=$id!==false && IPS_VariableExists($id)?$id:0;
        $formatted=$unit!==''?number_format((float)$value,1,'.','').' '.$unit:(string)$value;
        if($id>0 && GetValue($id)===$value) $formatted=GetValueFormatted($id);
        return ['variableId'=>$id,'ident'=>$ident,'value'=>$value,'formatted'=>$formatted,
            'unit'=>$unit,'binary'=>false,'source'=>$cache['sources'][$ident]??'Java'];
    }

    private function StoreInternalControlReading(string $ident,mixed $value,string $source): void
    {
        if($source!==$this->VisualizationSourceKey()) return;
        $cache=json_decode($this->GetBuffer('ControlSources'),true)??[];
        if(($cache['source']??'')!==$source) $cache=['source'=>$source,'idents'=>[],'values'=>[],'sources'=>[]];
        $cache['updatedAt']=time();$cache['idents'][$ident]=true;$cache['values'][$ident]=$value;$cache['sources'][$ident]='Java';
        $this->SetBuffer('ControlSources',json_encode($cache,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }

    private function ScheduleIndex(string $ident): ?int
    {
        if (!preg_match('/^set_([0-9]{3})$/D', $ident, $match)) return null;
        $index = (int)$match[1];
        return ($index >= 223 && $index <= 282) || ($index >= 406 && $index <= 505) ? $index : null;
    }

    private function setParameter(string $type, mixed $value): bool
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value)) {
            throw new InvalidArgumentException('Der Parameterwert muss eine endliche Zahl sein.');
        }

        $temperatureParameters = [
            'Anpassung_Temp' => [1, -5, 5],
            'Anpassung_WW' => [105, 30, 65],
            'Anpassung_RBE' => [1148, 0, 35]
        ];
        $modeParameters = [
            'Mode_Heizung' => [3, 4],
            'Mode_WW' => [4, 4],
            'Mode_Schwimmbad' => [119, 4],
            'Mode_Kuehlung' => [108, 1]
        ];

        // Vor dem Verbindungsaufbau validieren; ungültige Werte niemals senden.
        if (isset($temperatureParameters[$type])) {
            [$parameter, $min, $max] = $temperatureParameters[$type];
            if ($value < $min || $value > $max) {
                throw new InvalidArgumentException("$type muss zwischen $min und $max liegen.");
            }
            $rawValue = (int)round($value * 10);
        } elseif (isset($modeParameters[$type])) {
            [$parameter, $max] = $modeParameters[$type];
            if ($value < 0 || $value > $max || floor($value) != $value) {
                throw new InvalidArgumentException("Ungültige Betriebsart für $type.");
            }
            $rawValue = (int)$value;
        } elseif (($parameter = $this->ScheduleIndex($type)) !== null) {
            if ($value < -3600 || $value > 82800 || floor($value) != $value) {
                throw new InvalidArgumentException('Ungültiger Timerparameter oder Zeitwert.');
            }
            $rawValue = (int)$value + 3600;
        } else {
            throw new InvalidArgumentException("Unbekannter Parameter: $type");
        }

        return $this->Exchange(3002, [$parameter, $rawValue]) !== null;
    }

    private function getParameter(string $mode): void
    {
        if($mode==='Anpassung_WW') {
            $source=$this->VisualizationSourceKey();
            $raw=$this->ReadData(3004);
            if($raw!==null && array_key_exists(18,$raw) && $source===$this->VisualizationSourceKey()) {
                $value=$this->convertValueBasedOnID($raw[18],18);
                $this->StoreVisualizationPoints([18=>$value],true);
                $this->SetValueIfChanged($mode,$value);
                $this->StoreInternalControlReading($mode,$value,$source);
            }
            return;
        }

        $source=$this->VisualizationSourceKey();
        $datenRaw = $this->ReadData(3003);
        if ($datenRaw === null || $source!==$this->VisualizationSourceKey()) {
            return;
        }

        switch ($mode) {
            case 'Mode_Heizung':
            case 'Mode_WW':
            case 'Mode_Kuehlung':
            case 'Mode_Schwimmbad':
            case 'Anpassung_Temp':
            case 'Anpassung_RBE':
                // Index bestimmen
                $index = match ($mode) {
                    'Anpassung_Temp' => 1,
                    'Mode_Heizung'   => 3,
                    'Mode_WW'        => 4,
                    'Mode_Kuehlung'  => 108,
                    'Mode_Schwimmbad' => 119,
                    'Anpassung_RBE'  => 1148,
                    default          => null
                };
        
                if ($index === null || !isset($datenRaw[$index])) {
                    $this->SendDebug("Parameter $mode", "Index $index ungültig oder Wert nicht gefunden.", 0);
                    break;
                }
        
                // Wert aus dem Index holen
                $value = $datenRaw[$index];
        
                // Berechnungen basierend auf dem Modus durchführen
                if ($mode === 'Anpassung_Temp') {
                    if ($value > 2147483647) {
                        $value -= 4294967296;
                    }
                    $value *= 0.1;
                } elseif ($mode==='Anpassung_RBE') {
                    $value *= 0.1;
                }
        
                // Nur bei einer tatsächlichen Änderung schreiben.
                if ($this->SetValueIfChanged($mode, $value)) {
                    $this->SendDebug(
                        "Parameter $mode",
                        "Neuer Wert des Parameters $mode: $value von der Lux geholt und gespeichert",
                        0
                    );
                }
                $this->StoreInternalControlReading($mode,$value,$source);
                break;
        
            default: // Hier werden die ganzen Timer geholt
                if (strpos($mode, 'set_') === 0) {
                    $index = $this->ScheduleIndex($mode);
                    if ($index !== null && isset($datenRaw[$index])) {
                        $this->SetValueIfChanged($mode, $datenRaw[$index] - 3600);
                    }
                }
                break;
        }        
    }

    private function EfficiencySource(string $ident): array
    {
        return $ident === 'copfaktor'
            ? [$this->VisualizationSourceKey(), $this->ExternalMeterID('kwin')]
            : [$this->VisualizationSourceKey(), $this->ExternalMeterID('kwhin'), $this->ExternalMeterID('kwhout')];
    }

    private function PublishEfficiency(string $ident, float $value): void
    {
        // Store the result before any variable registration or VM_UPDATE callback.
        $this->SetBuffer('Efficiency_'.$ident, json_encode([
            'source'=>$this->EfficiencySource($ident), 'value'=>$value
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        if ($ident === 'jazfaktor' && @$this->GetIDForIdent($ident) === false) {
            $this->RegisterNativeControlVariable($ident, 'JAZ-Faktor', 8);
        }
        $this->SetValueIfChanged($ident, $value);
    }

    private function calc_cop(string $mode, float $value): void
    {
        $kwInVarId = $this->ExternalMeterID('kwin');

        if ($mode !== 'cop') return;
        if($kwInVarId > 0 && IPS_VariableExists($kwInVarId)) {
            $reading=['value'=>GetValue($kwInVarId),'unit'=>$this->GetVariableUnit($kwInVarId)];
            $power=$this->VisualizationPowerReading($reading,'kW');
        } else {
            $reading=$this->GetHybridVisualizationPoint('Leistungsaufnahme');
            $power=$reading===null?null:$this->VisualizationPowerReading($reading,'W');
        }
        if($power===null || !is_finite($value) || $value<0) return;
        $kw_in=$power['watts']/1000;
        if ((float)$kw_in == 0.0) {
            $this->PublishEfficiency('copfaktor', 0);
            $this->SendDebug('COP-Faktor', 'Eingangsleistung (kw_in) ist 0. COP-Faktor wurde auf 0 gesetzt.', 0);
            return;
        }

        // Bereits VOR dem Vergleich auf die tatsächlich angezeigte Genauigkeit runden.
        // So ändert sich die Variable nicht wegen unsichtbarer Nachkommastellen.
        $cop = round($value / (float)$kw_in, 1);
        $this->PublishEfficiency('copfaktor', $cop);
        $this->SendDebug('COP-Faktor', "Faktor: $cop berechnet (kw_in=$kw_in, Wärmeleistung=$value)", 0);
    }

    private function ExternalMeterID(string $property): int
    {
        // SelectVariable can save 1 for "Kein(e)". Keep unavailable real IDs intact.
        $id = $this->ReadPropertyInteger($property);
        return $id === 1 ? 0 : $id;
    }

    private function JAZResetCaption(): string
    {
        $last = $this->ReadAttributeInteger('JAZLastReset');
        return 'Letzter JAZ-Reset: ' . ($last ? date('d.m.Y H:i:s', $last) : 'noch keiner erfasst');
    }

    private function UpdateJAZLabels(): void
    {
        $this->UpdateFormField('JAZResetInfo', 'caption', $this->JAZResetCaption());
        $this->UpdateFormField('JAZPeriodInfo', 'caption', $this->JAZPeriodCaption());
    }

    private function JAZPeriodCaption(): string
    {
        if ($this->JAZCounter(true, false) === null) {
            return $this->ExternalMeterID('kwhin')
                ? 'Kein gültiger Stand des gewählten Stromzählers. Der bisherige JAZ-Wert bleibt erhalten.'
                : 'Stromverbrauch fehlt (ID 110312 + 110314). Bei reinem Java-Betrieb einen externen Stromzähler in kWh wählen.';
        }
        if ($this->JAZCounter(false, false) === null) {
            return $this->ExternalMeterID('kwhout')
                ? 'Kein gültiger Stand des gewählten Wärmezählers. Der bisherige JAZ-Wert bleibt erhalten.'
                : 'Wärmemenge fehlt (ID 151 + 152). Der bisherige JAZ-Wert bleibt erhalten.';
        }
        $since = $this->ReadAttributeInteger('JAZSince');
        if (!$since && $this->ReadAttributeInteger('JAZLastReset')) return 'Warte auf die nächsten gültigen Zählerstände.';
        if (!$since) return 'Arbeitszahl seit dem letzten Abgleich. Bei einem Zählerwechsel beginnt ein neuer Zeitraum.';
        return 'Arbeitszahl seit ' . date('d.m.Y H:i', $since) . (time() < strtotime('+1 year', $since)
            ? ' (noch kein volles Jahr).' : ' (gesamter Zeitraum).');
    }

    private function EnergyCounter(int $id): ?float
    {
        if (!IPS_VariableExists($id)) return null;
        $value = GetValue($id);
        return (is_float($value) || is_int($value)) && is_finite($value) && $value > 0 ? (float)$value : null;
    }

    private const JAZ_ELECTRICITY_IDS = [110312, 110314];
    private const JAZ_HEAT_IDS = [151, 152];

    private function JAZCounter(bool $electricity, bool $remember): ?float
    {
        $external = $this->ExternalMeterID($electricity ? 'kwhin' : 'kwhout');
        // Never replace a configured but unavailable external counter.
        if ($external) return $this->EnergyCounter($external);

        if ($electricity) {
            [$heatingID, $waterID] = self::JAZ_ELECTRICITY_IDS;
            $heat = $this->InternalReading($heatingID)['value'] ?? null;
            $water = $this->InternalReading($waterID)['value'] ?? null;
        } else {
            [$heatingID, $waterID] = self::JAZ_HEAT_IDS;
            $pair = $this->JAZHeatReadings();
            $heat = $pair[$heatingID]['value'] ?? null;
            $water = $pair[$waterID]['value'] ?? null;
        }
        if (!is_numeric($heat) || !is_numeric($water) || $heat < 0 || $water < 0) return null;
        $sum = round((float)$heat + (float)$water, 6);
        if (!is_finite($sum) || $sum <= 0) return null;

        // A permanently unused circuit may report zero, a previously active one may not.
        $attribute = $electricity ? 'JAZElectricityCounters' : 'JAZHeatCounters';
        $device = $this->ReadPropertyString('IPAddress');
        $seen = json_decode($this->ReadAttributeString($attribute), true);
        if (($seen['device'] ?? null) === $device
            && (($seen['heat'] && $heat == 0) || ($seen['water'] && $water == 0))) return null;
        $active = ['device'=>$device, 'heat'=>$heat > 0, 'water'=>$water > 0];
        if ($remember && $active !== $seen) {
            $this->WriteAttributeString($attribute, json_encode($active, JSON_THROW_ON_ERROR));
        }
        return $sum;
    }

    private function RefreshJAZ(): void
    {
        $in = $this->JAZCounter(true, true);
        $out = $this->JAZCounter(false, true);
        $missing = $in === null ? 'electricity' : ($out === null ? 'heat' : '');
        if ($missing !== $this->GetBuffer('JAZMissing')) {
            $this->SetBuffer('JAZMissing', $missing);
            $this->UpdateFormField('JAZPeriodInfo', 'caption', $this->JAZPeriodCaption());
        }
        if ($missing !== '') return;

        $input = $this->ExternalMeterID('kwhin');
        $output = $this->ExternalMeterID('kwhout');
        // A baseline from total electricity (110310) cannot be shared with the split meters.
        $meters = json_encode([$input ?: 'internal:'.implode('+', self::JAZ_ELECTRICITY_IDS), $output,
            $input && $output ? '' : $this->ReadPropertyString('IPAddress')], JSON_THROW_ON_ERROR);
        $previous = $this->ReadAttributeString('JAZMeters');
        $startIn = $this->ReadAttributeFloat('start_kwh_in');
        $startOut = $this->ReadAttributeFloat('start_value_out');
        // Prior versions could only have a baseline from an external input.
        $changed = $previous === '' ? !$input : $previous !== $meters;
        if ($previous !== $meters) $this->WriteAttributeString('JAZMeters', $meters);
        $now = time();
        $year = (int)date('Y', $now);
        $next = $this->ReadAttributeInteger('JAZNextResetYear');
        $annual = $this->ReadPropertyBoolean('JAZAnnualReset') && $next > 0 && $year >= $next;
        if ($annual || $changed || $startIn <= 0 || $startOut <= 0) {
            $this->WriteAttributeFloat('start_kwh_in', (float)$in);
            $this->WriteAttributeFloat('start_value_out', $out);
            $this->WriteAttributeInteger('JAZSince', $now);
            if ($annual) {
                $this->WriteAttributeInteger('JAZLastReset', $now);
                $this->WriteAttributeInteger('JAZNextResetYear', $year + 1);
            }
            $this->UpdateJAZLabels();
            $this->PublishEfficiency('jazfaktor', 0);
            $this->SendDebug('JAZ', 'Neuer Abgleich für ' . ($input ? 'Variable ' . $input : 'ID 110312 + 110314'), 0);
            return;
        }
        if ($in <= $startIn || $out < $startOut) return;
        $consumed = round($in - $startIn, 6);
        if ($consumed > 0) $this->PublishEfficiency('jazfaktor', round(round($out - $startOut, 6) / $consumed, 1));
    }

    public function reset_jaz(): void //Startwerte der JAZ-Berechnung zurücksetzen
    {
        $this->SetBuffer('Efficiency_jazfaktor', '');
        $this->WriteAttributeFloat('start_kwh_in', 0);
        $this->WriteAttributeFloat('start_value_out', 0);
        $this->WriteAttributeInteger('JAZSince', 0);
        $now = time();
        $this->WriteAttributeInteger('JAZLastReset', $now);
        if ($this->ReadPropertyBoolean('JAZAnnualReset')) {
            $this->WriteAttributeInteger('JAZNextResetYear', (int)date('Y', $now) + 1);
        }
        $this->UpdateJAZLabels();
        $this->SendDebug("JAZ-Reset", "Der Reset der Start-Werte zur JAZ-Berechnung wurde durchgeführt", 0);
    }

    /*
     * ================================================================
     * ZENTRALE ID-KONFIGURATION – JEDE ID GENAU EINE ZEILE
     * ================================================================
     * Format:
     * ID => [Typ, Profil, Umrechnung, Faktor, Nachkommastellen]
     *
     * Typ: bool | int | float | string
     * Umrechnung: factor | minus_correction | duration | hours | ascii | ip
     */

    private const DATA_POINT_CONFIG = [
        0 => ['name' => 'unbekannt_0', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        1 => ['name' => 'unbekannt_1', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        2 => ['name' => 'unbekannt_2', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        3 => ['name' => 'unbekannt_3', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        4 => ['name' => 'unbekannt_4', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        5 => ['name' => 'unbekannt_5', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        6 => ['name' => 'unbekannt_6', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        7 => ['name' => 'unbekannt_7', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        8 => ['name' => 'unbekannt_8', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        9 => ['name' => 'unbekannt_9', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        10 => ['name' => 'Vorlauftemperatur_Heizkreis', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        11 => ['name' => 'Ruecklauftemperatur_Heizkreis', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        12 => ['name' => 'Ruecklauf_Soll_Heizkreis', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        13 => ['name' => 'Ruecklauftemperatur_im_Trennspeicher', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        14 => ['name' => 'Heisgastemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        15 => ['name' => 'Aussentemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        16 => ['name' => 'Durchschnittstemperatur_Aussen_ueber_24_h', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        17 => ['name' => 'Warmwasser_Ist_Temperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        18 => ['name' => 'Warmwasser_Soll_Temperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        19 => ['name' => 'Waermequellen_Eintrittstemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        20 => ['name' => 'Waermequellen_Austrittstemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        21 => ['name' => 'Mischkreis_1_Vorlauftemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        22 => ['name' => 'Mischkreis_1_Vorlauf_Soll_Temperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        23 => ['name' => 'Raumtemperatur_Raumstation_1', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        24 => ['name' => 'Mischkreis_2_Vorlauftemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        25 => ['name' => 'Mischkreis_2_Vorlauf_Soll_Temperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        26 => ['name' => 'Fuehler_Solarkollektor', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        27 => ['name' => 'Fuehler_Solarspeicher', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        28 => ['name' => 'Fuehler_externe_Energiequelle', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        29 => ['name' => 'Eingang_Abtauende_Soledruck_Durchfluss', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        30 => ['name' => 'Eingang_Brauchwarmwasserthermostat', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        31 => ['name' => 'Eingang_EVU_Sperre', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        32 => ['name' => 'Eingang_Hochdruck_Kaeltekreis', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        33 => ['name' => 'Eingang_Motorschutz_OK', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        34 => ['name' => 'Eingang_Niederdruck', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        35 => ['name' => 'Eingang_Ueberwachungskontakt_fuer_Potentiostat', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        36 => ['name' => 'Eingang_Schwimmbadthermostat', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        37 => ['name' => 'Ausgang_Abtauventil', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        38 => ['name' => 'Ausgang_Brauchwasserpumpe_Umstellventil', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        39 => ['name' => 'Ausgang_Heizungsumwaelzpumpe', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        40 => ['name' => 'Ausgang_Mischkreis_1_Auf', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        41 => ['name' => 'Ausgang_Mischkreis_1_Zu', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        42 => ['name' => 'Ausgang_Ventilation_Lueftung', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        43 => ['name' => 'Ausgang_Solepumpe_Ventilator', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        44 => ['name' => 'Ausgang_Verdichter_1', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        45 => ['name' => 'Ausgang_Verdichter_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        46 => ['name' => 'Ausgang_Zirkulationspumpe', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        47 => ['name' => 'Ausgang_Zusatzumwaelzpumpe', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        48 => ['name' => 'Ausgang_Steuersignal_Zusatzheizung_v_Heizung', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        49 => ['name' => 'Ausgang_Steuersignal_Zusatzheizung_Stoersignal', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        50 => ['name' => 'Ausgang_Zusatzheizung_3', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        51 => ['name' => 'Ausgang_Pumpe_Mischkreis_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        52 => ['name' => 'Ausgang_Solarladepumpe', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        53 => ['name' => 'Ausgang_Schwimmbadpumpe', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        54 => ['name' => 'Ausgang_Mischkreis_2_Zu', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        55 => ['name' => 'Ausgang_Mischkreis_2_Auf', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        56 => ['name' => 'Betriebsstunden_Verdichter_1', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        57 => ['name' => 'Impulse_Verdichter_1', 'type' => 'int', 'profile' => 'WPLUX.Imp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        58 => ['name' => 'Betriebsstunden_Verdichter_2', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        59 => ['name' => 'Impulse_Verdichter_2', 'type' => 'int', 'profile' => 'WPLUX.Imp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        60 => ['name' => 'Betriebsstunden_Zweiter_Waermeerzeuger_1', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        61 => ['name' => 'Betriebsstunden_Zweiter_Waermeerzeuger_2', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        62 => ['name' => 'Betriebsstunden_Zweiter_Waermeerzeuger_3', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        63 => ['name' => 'Betriebsstunden_Waermepumpe', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        64 => ['name' => 'Betriebsstunden_Heizung', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        65 => ['name' => 'Betriebsstunden_Warmwasser', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        66 => ['name' => 'Betriebsstunden_Kuehlung', 'type' => 'int', 'profile' => 'WPLUX.Std', 'conversion' => 'hours', 'factor' => 1, 'decimals' => 1],
        67 => ['name' => 'Waermepumpe_laeuft_seit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        68 => ['name' => 'Zweiter_Waermeerzeuger_1_laeuft_seit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        69 => ['name' => 'Zweiter_Waermeerzeuger_2_laeuft_seit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        70 => ['name' => 'Netzeinschaltverzoegerung', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        71 => ['name' => 'Schaltspielsperre_Aus', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        72 => ['name' => 'Schaltspielsperre_Ein', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        73 => ['name' => 'Verdichter_Standzeit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        74 => ['name' => 'Heizungsregler_Mehr_Zeit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        75 => ['name' => 'Heizungsregler_Weniger_Zeit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        76 => ['name' => 'Thermische_Desinfektion_laeuft_seit', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        77 => ['name' => 'Sperre_Warmwasser', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        78 => ['name' => 'Waermepumpentyp', 'type' => 'int', 'profile' => 'WPLUX.Typ', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        79 => ['name' => 'Bivalenzstufe', 'type' => 'int', 'profile' => 'WPLUX.Biv', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        80 => ['name' => 'Betriebszustand', 'type' => 'int', 'profile' => 'WPLUX.BZ', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        81 => ['name' => 'SoftStand1', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        82 => ['name' => 'SoftStand2', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        83 => ['name' => 'SoftStand3', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        84 => ['name' => 'SoftStand4', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        85 => ['name' => 'SoftStand5', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        86 => ['name' => 'SoftStand6', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        87 => ['name' => 'SoftStand7', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        88 => ['name' => 'SoftStand8', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        89 => ['name' => 'SoftStand9', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        90 => ['name' => 'SoftStand10', 'type' => 'string', 'profile' => '', 'conversion' => 'ascii', 'factor' => 1, 'decimals' => 1],
        91 => ['name' => 'IP_Adresse', 'type' => 'string', 'profile' => '', 'conversion' => 'ip', 'factor' => 1, 'decimals' => 1],
        92 => ['name' => 'Subnetzmaske', 'type' => 'string', 'profile' => '', 'conversion' => 'ip', 'factor' => 1, 'decimals' => 1],
        93 => ['name' => 'Broadcast_Adresse', 'type' => 'string', 'profile' => '', 'conversion' => 'ip', 'factor' => 1, 'decimals' => 1],
        94 => ['name' => 'Standard_Gateway', 'type' => 'string', 'profile' => '', 'conversion' => 'ip', 'factor' => 1, 'decimals' => 1],
        95 => ['name' => 'Zeitstempel_Fehler_0', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        96 => ['name' => 'Zeitstempel_Fehler_1', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        97 => ['name' => 'Zeitstempel_Fehler_2', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        98 => ['name' => 'Zeitstempel_Fehler_3', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        99 => ['name' => 'Zeitstempel_Fehler_4', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        100 => ['name' => 'Fehlercode_Fehler_0', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        101 => ['name' => 'Fehlercode_Fehler_1', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        102 => ['name' => 'Fehlercode_Fehler_2', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        103 => ['name' => 'Fehlercode_Fehler_3', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        104 => ['name' => 'Fehlercode_Fehler_4', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        105 => ['name' => 'Anzahl_der_Fehler', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        106 => ['name' => 'Grund_Abschaltung_0', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        107 => ['name' => 'Grund_Abschaltung_1', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        108 => ['name' => 'Grund_Abschaltung_2', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        109 => ['name' => 'Grund_Abschaltung_3', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        110 => ['name' => 'Grund_Abschaltung_4', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        111 => ['name' => 'Zeitstempel_Abschaltung_0', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        112 => ['name' => 'Zeitstempel_Abschaltung_1', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        113 => ['name' => 'Zeitstempel_Abschaltung_2', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        114 => ['name' => 'Zeitstempel_Abschaltung_3', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        115 => ['name' => 'Zeitstempel_Abschaltung_4', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        116 => ['name' => 'Comfort_Platine_installiert', 'type' => 'bool', 'profile' => 'WPLUX.Comf', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        117 => ['name' => 'Status_Zeile_1', 'type' => 'int', 'profile' => 'WPLUX.Men1', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        118 => ['name' => 'Status_Zeile_2', 'type' => 'int', 'profile' => 'WPLUX.Men2', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        119 => ['name' => 'Status_Zeile_3', 'type' => 'int', 'profile' => 'WPLUX.Men3', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        120 => ['name' => 'Zeit_seit_in_von_Wert_118', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        121 => ['name' => 'Stufe_Ausheizprogramm', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        122 => ['name' => 'Temperatur_Ausheizprogramm', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        123 => ['name' => 'Laufzeit_Ausheizprogramm', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        124 => ['name' => 'Brauchwasser_aktiv_inaktiv_Symbol', 'type' => 'bool', 'profile' => 'WPLUX.Akt', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        125 => ['name' => 'Heizung_Symbol', 'type' => 'int', 'profile' => 'WPLUX.HzState', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        126 => ['name' => 'Mischkreis_1_Symbol', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        127 => ['name' => 'Mischkreis_2_Symbol', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        128 => ['name' => 'Einstellung_Kurzprogramm', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        129 => ['name' => 'Status_Slave_1', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        130 => ['name' => 'Status_Slave_2', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        131 => ['name' => 'Status_Slave_3', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        132 => ['name' => 'Status_Slave_4', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        133 => ['name' => 'Status_Slave_5', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        134 => ['name' => 'Aktuelle_Zeit_der_Waermepumpe', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        135 => ['name' => 'Mischkreis_3_Symbol', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        136 => ['name' => 'Mischkreis_3_Vorlauf_Soll_Temperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        137 => ['name' => 'Mischkreis_3_Vorlauftemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        138 => ['name' => 'Ausgang_Mischkreis_3_Zu', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        139 => ['name' => 'Ausgang_Mischkreis_3_Auf', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        140 => ['name' => 'Pumpe_Mischkreis_3', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        141 => ['name' => 'Zeit_bis_Abtauen', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        142 => ['name' => 'Raumtemperatur_Raumstation_2', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        143 => ['name' => 'Raumtemperatur_Raumstation_3', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        144 => ['name' => 'Schaltuhr_Schwimmbad_Symbol', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        145 => ['name' => 'Betriebsstunden_Schwimmbad', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        146 => ['name' => 'Freigabe_Kuehlung', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        147 => ['name' => 'Analoges_Eingangssignal', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        148 => ['name' => 'SonderZeichen', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        149 => ['name' => 'Zirkulationspumpen_Symbol', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        150 => ['name' => 'WebsrvProgrammWerteBeobarten', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        151 => ['name' => 'Waermemengenzaehler_Heizung', 'type' => 'float', 'profile' => '~Electricity', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        152 => ['name' => 'Waermemengenzaehler_Brauchwasser', 'type' => 'float', 'profile' => '~Electricity', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        153 => ['name' => 'Waermemengenzaehler_Schwimmbad', 'type' => 'float', 'profile' => '~Electricity', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        154 => ['name' => 'Waermemengenzaehler_Gesamt', 'type' => 'float', 'profile' => '~Electricity', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        155 => ['name' => 'Waermemengenzaehler_Durchfluss', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        156 => ['name' => 'Analog_Ausgang_1', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        157 => ['name' => 'Analog_Ausgang_2', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        158 => ['name' => 'Sperre_zweiter_Verdichter_Heissgas', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        159 => ['name' => 'Zulufttemperatur', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        160 => ['name' => 'Ablufttemperatur', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        161 => ['name' => 'Betriebstundenzaehler_Solar', 'type' => 'string', 'profile' => '', 'conversion' => 'duration', 'factor' => 1, 'decimals' => 1],
        162 => ['name' => 'Analog_Ausgang_3', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        163 => ['name' => 'Analog_Ausgang_4', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        164 => ['name' => 'Zuluft_Ventilator_Abtaufunktion', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        165 => ['name' => 'Abluft_Ventilator', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        166 => ['name' => 'Ausgang_VSK', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        167 => ['name' => 'Ausgang_FRH', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        168 => ['name' => 'Analog_Eingang_2', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        169 => ['name' => 'Analog_Eingang_3', 'type' => 'float', 'profile' => '~Volt', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        170 => ['name' => 'Eingang_SAX', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        171 => ['name' => 'Eingang_SPL', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        172 => ['name' => 'Lueftungsplatine_verbaut', 'type' => 'bool', 'profile' => 'WPLUX.Comf', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        173 => ['name' => 'Durchfluss_Waermequelle', 'type' => 'int', 'profile' => 'WPLUX.lh', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        174 => ['name' => 'LIN_BUS_verbaut', 'type' => 'bool', 'profile' => 'WPLUX.Comf', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        175 => ['name' => 'Temperatur_Ansaug_Verdampfer', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        176 => ['name' => 'Temperatur_Ansaug_Verdichter', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        177 => ['name' => 'Temperatur_Verdichter_Heizung', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        178 => ['name' => 'Ueberhitzung', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        179 => ['name' => 'Ueberhitzung_Soll', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        180 => ['name' => 'Hochdruck', 'type' => 'float', 'profile' => 'WPLUX.Pres', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 2],
        181 => ['name' => 'Niederdruck', 'type' => 'float', 'profile' => 'WPLUX.Pres', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 2],
        182 => ['name' => 'Ausgang_Verdichterheizung', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        183 => ['name' => 'Steuersignal_Umwaelzpumpe', 'type' => 'float', 'profile' => '~Valve.F', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        184 => ['name' => 'Ventilator_Drehzahl', 'type' => 'int', 'profile' => 'WPLUX.Fan', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        185 => ['name' => 'EVU_2', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        186 => ['name' => 'Sicherheits_Temperatur_Begrenzer_Fussbodenheizung', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        187 => ['name' => 'Leistung_Sollwert', 'type' => 'float', 'profile' => '~Electricity', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        188 => ['name' => 'Leistung_Istwert', 'type' => 'float', 'profile' => '~Electricity', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        189 => ['name' => 'Temperatur_Vorlauf_Soll', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        190 => ['name' => 'Software_Stand_SEC_Board', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        191 => ['name' => 'Betriebszustand_SEC_Board', 'type' => 'int', 'profile' => 'WPLUX.Bet', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        192 => ['name' => 'Vierwegeventil', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        193 => ['name' => 'Verdichterdrehzahl', 'type' => 'int', 'profile' => 'WPLUX.Ver', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        194 => ['name' => 'Verdichtertemperatur_EVI_Enhanced_Vapour_Injection', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        195 => ['name' => 'Ansaugtemperatur_EVI', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        196 => ['name' => 'Ueberhitzung_EVI', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        197 => ['name' => 'Ueberhitzung_EVI_Sollwert', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        198 => ['name' => 'Kondensationstemperatur', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        199 => ['name' => 'Fluessigtemperatur_EEV_elektronisches_Expansionsventil', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        200 => ['name' => 'Unterkuehlung_EEV', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        201 => ['name' => 'Druck_EVI', 'type' => 'float', 'profile' => 'WPLUX.Pres', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        202 => ['name' => 'Spannung_Inverter', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        203 => ['name' => 'Temperarturfuehler_Heissgas_2', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        204 => ['name' => 'Temperaturfuehler_Waermequelleneintritt_2', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        205 => ['name' => 'Ansaugtemperatur_Verdampfer_2', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        206 => ['name' => 'Ansaugtemperatur_Verdichter_2', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        207 => ['name' => 'Temperatur_Verdichter_2_Heizung', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        208 => ['name' => 'Ueberhitzung_2', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        209 => ['name' => 'Ueberhitzung_Soll_2', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        210 => ['name' => 'Hochdruck_2', 'type' => 'float', 'profile' => 'WPLUX.Pres', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        211 => ['name' => 'Niederdruck_2', 'type' => 'float', 'profile' => 'WPLUX.Pres', 'conversion' => 'factor', 'factor' => 0.01, 'decimals' => 1],
        212 => ['name' => 'Eingang_Druckschalter_Hochdruck_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        213 => ['name' => 'Ausgang_Abtauventil_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        214 => ['name' => 'Ausgang_Solepumpe_Ventilator_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        215 => ['name' => 'Ausgang_Verdichter_1_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        216 => ['name' => 'Ausgang_Verdichter_Heizung_2', 'type' => 'bool', 'profile' => '~Switch', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        217 => ['name' => 'Grund_Abschaltung_0_im_Speicher', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        218 => ['name' => 'Grund_Abschaltung_1_im_Speicher', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        219 => ['name' => 'Grund_Abschaltung_2_im_Speicher', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        220 => ['name' => 'Grund_Abschaltung_3_im_Speicher3', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        221 => ['name' => 'Grund_Abschaltung_4_im_Speicher', 'type' => 'int', 'profile' => 'WPLUX.Off', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        222 => ['name' => 'Zeitstempel_Abschaltung_0_im_Speicher', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        223 => ['name' => 'Zeitstempel_Abschaltung_1_im_Speicher', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        224 => ['name' => 'Zeitstempel_Abschaltung_2_im_Speicher', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        225 => ['name' => 'Zeitstempel_Abschaltung_3_im_Speicher', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        226 => ['name' => 'Zeitstempel_Abschaltung_4_im_Speicher', 'type' => 'int', 'profile' => '~UnixTimestamp', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        227 => ['name' => 'Raumtemperatur_Istwert', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        228 => ['name' => 'Raumtemperatur_Sollwert', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        229 => ['name' => 'Temperatur_Brauchwasser_Oben', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        230 => ['name' => 'Waermepumpen_Typ_2', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        231 => ['name' => 'Verdichterfrequenz', 'type' => 'int', 'profile' => 'WPLUX.Ver', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        232 => ['name' => 'Vapourisation_Temperature', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        233 => ['name' => 'Liquefaction_Temperature', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        234 => ['name' => 'unbekannt_234', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        235 => ['name' => 'unbekannt_235', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        236 => ['name' => 'Verdichterfrequenz_Soll', 'type' => 'int', 'profile' => 'WPLUX.Ver', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        237 => ['name' => 'Freq_VD_Min', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        238 => ['name' => 'Freq_VD_Max', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        239 => ['name' => 'VBO_Temp_Spread_Soll', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        240 => ['name' => 'VBO_Temp_Spread_Ist', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        241 => ['name' => 'Steuersignal_Umwaelzpumpe_2', 'type' => 'float', 'profile' => '~Valve.F', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        242 => ['name' => 'HUP_Temp_Spread_Soll', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        243 => ['name' => 'HUP_Temp_Spread_Ist', 'type' => 'float', 'profile' => '~Temperature.Difference', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        244 => ['name' => 'Temperatur_VLMax', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        245 => ['name' => 'Temperatur_VLMax_2', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        246 => ['name' => 'SEC_EVi', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        247 => ['name' => 'SEC_EEV', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        248 => ['name' => 'Time_ZWE3_akt', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        249 => ['name' => 'Fluessigkeitstemperatur_vor_EEV_Heizen', 'legacyIdent' => 'unbekannt_249', 'label' => 'Flüssigkeitstemperatur vor EEV Heizen', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        250 => ['name' => 'Fluessigkeitstemperatur_vor_EEV_Kuehlen', 'legacyIdent' => 'unbekannt_250', 'label' => 'Flüssigkeitstemperatur vor EEV Kühlen', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        251 => ['name' => 'Unterkuehlung', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        252 => ['name' => 'unbekannt_252', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        253 => ['name' => 'unbekannt_253', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        254 => ['name' => 'Flow_Rate', 'type' => 'int', 'profile' => 'WPLUX.lh', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        255 => ['name' => 'unbekannt_255', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        256 => ['name' => 'unbekannt_256', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        257 => ['name' => 'Waermeleistung', 'type' => 'float', 'profile' => 'WPLUX.kW', 'conversion' => 'factor', 'factor' => 0.001, 'decimals' => 2],
        258 => ['name' => 'RBE_Version', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        259 => ['name' => 'unbekannt_259', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        260 => ['name' => 'unbekannt_260', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        261 => ['name' => 'unbekannt_261', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        262 => ['name' => 'unbekannt_262', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        263 => ['name' => 'unbekannt_263', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        264 => ['name' => 'unbekannt_264', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        265 => ['name' => 'unbekannt_265', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        266 => ['name' => 'unbekannt_266', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        267 => ['name' => 'Desired_Room_Temperature', 'type' => 'float', 'profile' => '~Temperature', 'conversion' => 'minus_correction', 'factor' => 0.1, 'decimals' => 1],
        268 => ['name' => 'Leistungsaufnahme', 'type' => 'float', 'profile' => '~Watt', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        269 => ['name' => 'unbekannt_269', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        270 => ['name' => 'unbekannt_270', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        271 => ['name' => 'unbekannt_271', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        272 => ['name' => 'unbekannt_272', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        273 => ['name' => 'unbekannt_273', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        274 => ['name' => 'unbekannt_274', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
        275 => ['name' => 'unbekannt_275', 'type' => 'string', 'profile' => '', 'conversion' => 'factor', 'factor' => 1, 'decimals' => 1],
    ];
}
