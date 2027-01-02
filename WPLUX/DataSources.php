<?php

/** Reading preferences never choose a write transport or create a second measurement object. */
trait LuxtronikDataSources
{
    /** Apply the displayed measurement list explicitly; never changes a write setting. */
    public function ApplyMeasurementSource(string $Source, string $Values): void
    {
        if ($this->InvalidSelectionProperty() !== null) throw new RuntimeException('Ungültige Auswahlliste.');
        if(!in_array($Source,['java','websocket','modbus'],true)) throw new InvalidArgumentException('Unbekannte Lesequelle.');
        $displayed=json_decode($Values,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($displayed) || !array_is_list($displayed) || !str_starts_with(ltrim($Values),'[')) throw new InvalidArgumentException('Ungültige Messwertliste.');
        $rows=[];$selections=$this->SHISelections();
        foreach(json_decode($this->ReadPropertyString('IDListe'),true)??[] as $row) $rows[(int)$row['id']]=$row;
        foreach($displayed as $row) {
            if(!is_array($row) || !isset($row['id']) || !is_numeric($row['id']) || (int)$row['id']<=0
                || (float)$row['id']!==(float)(int)$row['id'] || !isset($row['enabled']) || !is_bool($row['enabled'])) {
                throw new InvalidArgumentException('Ungültiger Messwerteintrag.');
            }
            $id=(int)$row['id'];
            if(($selections[$id]['bank']??'')==='holding') continue;
            $rows[$id]=array_replace($rows[$id]??[],array_intersect_key($row,array_flip(['id','enabled','preferredSource'])));
            $rows[$id]['id']=$id;
        }
        $ids=array_keys(self::DATA_POINT_CONFIG+$this->WebDefinitions()+$selections+$rows);
        $changed=0;
        foreach($ids as $id) {
            if($id<10 || !in_array($Source,$this->MeasurementSources($id),true)) continue;
            $row=$rows[$id]??['id'=>$id,'enabled'=>false];
            if(($row['preferredSource']??'java')!==$Source) ++$changed;
            $row['preferredSource']=$Source;$rows[$id]=$row;
        }
        ksort($rows,SORT_NUMERIC);
        IPS_SetProperty($this->InstanceID,'MeasurementBulkSource',$Source);
        IPS_SetProperty($this->InstanceID,'IDListe',json_encode(array_values($rows),JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($this->InstanceID);
        foreach(json_decode($this->GetConfigurationForm(),true,512,JSON_THROW_ON_ERROR)['elements'] as $element) {
            if(($element['name']??'')==='IDListe') $this->UpdateFormField('IDListe','values',json_encode($element['values'],JSON_THROW_ON_ERROR));
        }
        $this->UpdateFormField('MeasurementBulkResult','caption',$changed.' Messwerte auf '.['java'=>'Java','websocket'=>'WebSocket','modbus'=>'Modbus/SHI'][$Source].' umgestellt.');
    }

    private function MeasurementSources(int $id): array
    {
        $sources=[];
        $java=json_decode($this->GetBuffer('JavaAvailability'),true)??[];
        $javaCount=($java['source']??'')===$this->VisualizationSourceKey()
            ?($java['lastSuccessfulCount']??(empty($java['failed'])?($java['count']??null):null)):null;
        if($id>=0 && $id<self::MAX_RESPONSE_VALUES && ($javaCount===null || $id<(int)$javaCount)) $sources[]='java';
        if(isset($this->WebDefinitions()[$id]) && $this->InterfaceSupport('websocket')!==false) $sources[]='websocket';
        $shi=$this->SHISelections()[$id]??null;
        if($shi!==null && $shi['bank']!=='holding' && $this->InterfaceSupport('modbus')!==false) $sources[]='modbus';
        return $sources;
    }

    private function MeasurementSourceOrder(int $id): array
    {
        $available=$this->MeasurementSources($id);
        if($available===[]) return [];
        $preferred=$this->ReadPropertyString('MeasurementBulkSource');
        foreach($this->MeasurementRows() as $row)
            if((int)($row['id']??0)===$id) {$preferred=$row['preferredSource']??$preferred;break;}
        if(!in_array($preferred,$available,true)) $preferred=$available[0];
        return array_values(array_unique([$preferred,...$available]));
    }

    private function MeasurementIDForIdent(string $ident): ?int
    {
        foreach(self::DATA_POINT_CONFIG as $id=>$point) if($point['name']===$ident) return $id;
        foreach($this->WebDefinitions() as $id=>$point) if($point['ident']===$ident) return $id;
        foreach($this->SHISelections() as $id=>$point) if($point['ident']===$ident && $point['bank']!=='holding') return $id;
        if(preg_match('/^ID_(\d+)$/D',$ident,$match) && (int)$match[1]<self::MAX_RESPONSE_VALUES) return (int)$match[1];
        return null;
    }

    private function MeasurementIdent(int $id): ?string
    {
        if($id>=0 && $id<self::MAX_RESPONSE_VALUES) return $this->GetDataPointConfig($id)['name'];
        return $this->WebDefinitions()[$id]['ident']??$this->SHISelections()[$id]['ident']??null;
    }

    private function MeasurementFromSource(string $ident,string $source): ?array
    {
        $reading = match($source) {
            'java'=>$this->GetCachedVisualizationPoint($ident),
            'websocket'=>$this->GetWebEEVPoint($ident),
            'modbus'=>$this->GetSHIVisualizationPoint($ident),
            default=>null
        };
        // Some controllers report a permanent or transient zero for total heat.
        // Treat it as missing so the next source can serve the same object.
        if ($ident === self::DATA_POINT_CONFIG[154]['name'] && ($reading['value'] ?? 0) <= 0) return null;
        return $reading;
    }

    private function InternalReading(int $id): ?array
    {
        if (in_array($id, self::JAZ_HEAT_IDS, true) && !$this->ExternalMeterID('kwhout')) {
            return $this->JAZHeatReadings()[$id] ?? null;
        }
        return $this->MeasurementReading($id, $this->MeasurementSources($id));
    }

    private const JAZ_HEAT_SOURCES = ['websocket', 'java'];

    // The two protocols can report different totals. Never mix their heat counters.
    private function JAZHeatReadings(): array
    {
        foreach (self::JAZ_HEAT_SOURCES as $source) {
            $pair = [];
            foreach (self::JAZ_HEAT_IDS as $id) {
                if (!in_array($source, $this->MeasurementSources($id), true)) continue 2;
                $reading = $this->MeasurementReading($id, [$source]);
                if ($reading === null) continue 2;
                $pair[$id] = $reading;
            }
            return $pair;
        }
        return [];
    }

    private function MeasurementReading(int $id, ?array $order = null): ?array
    {
        $ident=$this->MeasurementIdent($id);
        if($ident===null) return null;
        foreach($order ?? $this->MeasurementSourceOrder($id) as $source) {
            $reading=$this->MeasurementFromSource($ident,$source);
            if($reading!==null) return $reading;
        }
        return null;
    }

    /** Shared requests serve both consumers, even when their preferred sources differ. */
    private function ShouldReadMeasurement(int $id, string $source, array $consumers): bool
    {
        if (isset($consumers['internal'])) {
            $order = $this->MeasurementSources($id);
            if (in_array($id, self::JAZ_HEAT_IDS, true)) {
                $order = array_intersect(self::JAZ_HEAT_SOURCES, $order);
            }
            if ($this->SourceNeeded($id, $source, $order)) return true;
        }
        return isset($consumers['variable']) && $this->SourceNeeded($id, $source, $this->MeasurementSourceOrder($id));
    }

    private function SourceNeeded(int $id, string $source, array $order): bool
    {
        $ident=$this->MeasurementIdent($id);
        if($ident===null) return false;
        foreach($order as $candidate) {
            if($candidate===$source) return true;
            if($candidate==='java' ? $this->JavaHasMeasurement($ident) : $this->MeasurementFromSource($ident,$candidate)!==null) return false;
        }
        return false;
    }

    private function RequiredMeasurements(bool $modbus = false): array
    {
        $needed = [];
        foreach ($this->InternalMeasurementIDs() as $id=>$_) $needed[$id]['internal'] = true;
        foreach ([400001, 400002, 400020] as $id) $needed[$id]['internal'] = true;
        if ($modbus && !$this->JavaHasMeasurement('Status_Zeile_1') && $this->InterfaceSupport('modbus') === true) {
            $needed[110201]['internal'] = true;
        }
        if (!$this->ExternalMeterID('kwhin') && (!$modbus || (
            $this->InterfaceSupport('modbus') === true
            && (isset($this->WebEEVCache()['queriedAt']) || $this->InterfaceSupport('websocket') === false)
            && $this->JAZCounter(false, false) !== null
        ))) {
            foreach (self::JAZ_ELECTRICITY_IDS as $id) $needed[$id]['internal'] = true;
        }
        foreach ($this->MeasurementRows() as $row) {
            if (!empty($row['enabled'])) $needed[(int)$row['id']]['variable'] = true;
        }
        return $needed;
    }

    private function UpdateMeasurementSupplements(): void
    {
        $cycleStarted=microtime(true);
        // A preferred Modbus value must be attempted before deciding whether WebSocket is needed.
        $needed=$this->RequiredMeasurements();
        foreach($needed as $id=>$use) if(isset($use['variable']) && ($this->MeasurementSourceOrder($id)[0]??'')==='modbus') {
            $this->UpdateModbusSupplement(true,$cycleStarted);break;
        }
        $this->UpdateWebEEV($cycleStarted);
        $this->ProbeUncertainSHIFirmware();
        $this->UpdateModbusSupplement(false,$cycleStarted);
        $this->LogControllerFaultChange();
        $this->PublishMeasurements();
        $this->RefreshDerivedMeasurements();
        foreach($needed as $id=>$use) {
            if (!isset($use['internal'])) continue;
            $reading=$this->InternalReading($id);
            if($reading!==null) $this->SendDebug('Datenquelle intern',$reading['ident'].': '.$reading['source'].' = '.$reading['formatted'],0);
        }
    }

    private function LogControllerFaultChange(): void
    {
        // Only evaluate the completed poll, never an intermediate cache or tile refresh.
        $lock = 'WPLUX.Fault.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 100)) return;
        try {
            $fault = $this->GetCurrentFaultData();
            if ($fault['active'] === null) return;

            $address = $this->ReadPropertyString('IPAddress');
            $saved = json_decode($this->ReadAttributeString('LoggedControllerFault'), true);
            $previous = ($saved['address'] ?? null) === $address ? $saved['code'] : 0;
            // 0 = clear, -1 = active without a code. A missing code never clears a known one.
            $code = $fault['active'] ? ($fault['code'] ?? -1) : 0;
            if ($code === $previous || ($code === -1 && $previous !== 0)) return;

            if ($code === 0) {
                $message = $previous > 0 ? "Störung $previous behoben" : 'Störung behoben';
                if (!$this->LogMessage($message, KL_MESSAGE)) return;
            } elseif ($previous !== -1) {
                // If the code arrives late, only remember it for the all-clear.
                if (!$this->LogMessage($this->ControllerFaultMessage($code), KL_ERROR)) return;
            }
            $this->WriteAttributeString('LoggedControllerFault', $code === 0 ? '' :
                json_encode(['address'=>$address, 'code'=>$code], JSON_THROW_ON_ERROR));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ControllerFaultMessage(int $code): string
    {
        if ($code < 0) return 'Störung aktiv (Fehlercode nicht verfügbar)';
        $message = "Störung $code";
        foreach ($this->GetFaultHistoryData()['entries'] as $entry) {
            if ($entry['code'] !== $code) continue;
            $description = trim(preg_replace('/[[:cntrl:]]+|\s*\(\d+\)\s*$/u', ' ', $entry['text']) ?? '');
            if ($description !== '' && $description !== "Fehlercode $code") return $message . ' – ' . $description;
        }
        return $message;
    }

    private function PublishMeasurements(): void
    {
        if(!$this->ReadPropertyBoolean('InstanceStatus')) return;
        $shi=$this->SHISelections();$web=$this->WebDefinitions();
        foreach($this->MeasurementRows() as $row) {
            $id=(int)($row['id']??0);
            if(empty($row['enabled']) || ($shi[$id]['bank']??'')==='holding') continue;
            $reading=$this->MeasurementReading($id);
            if($reading===null) continue;
            $ident=$reading['ident'];
            if($id>=0 && $id<self::MAX_RESPONSE_VALUES) {
                $ident=$this->JavaVariableIdent($id);
                if(@$this->GetIDForIdent($ident)===false) $this->CreateOrUpdateVariable($ident,$reading['value'],$id);
                else $this->SetValueIfChanged($ident,$reading['value']);
            } elseif(isset($shi[$id])) {
                $this->EnsureSHIVariable($shi[$id]);
                $this->SetValueIfChanged($ident,$reading['value']);
            } elseif(isset($web[$id])) {
                $this->EnsureWebVariable($id,$web[$id]);
                $this->SetValueIfChanged($ident,$reading['value']);
            }
            $this->SendDebug('Datenquelle',$ident.': '.$reading['source'].' = '.$reading['formatted'],0);
        }
    }

    private function RefreshDerivedMeasurements(): void
    {
        $power=$this->GetHybridVisualizationPoint('Waermeleistung');
        if($power!==null) $this->calc_cop('cop',(float)$power['value']);
        $this->RefreshJAZ();
    }

    /** New control list wins; old selections remain usable until the next configuration save. */
    private function SHIControlSelection(): array
    {
        $result=[];$selections=$this->SHISelections();
        foreach(['IDListe','SHIControlList'] as $property)
            foreach(json_decode($this->ReadPropertyString($property),true)??[] as $row) {
                $id=(int)($row['id']??0);
                if(($selections[$id]['bank']??'')==='holding' && isset($row['enabled'])) $result[$id]=!empty($row['enabled']);
            }
        return $result;
    }

    /** Earlier beta versions used native Java Idents for SHI; retain those objects instead of deleting history. */
    private function IsRetainedLegacySHIControl(string $ident): bool
    {
        $selection=['Anpassung_Temp'=>310002,'Anpassung_WW'=>310006,'Anpassung_RBE'=>310060][$ident]??null;
        return $selection!==null && !$this->SharedNumericControlEnabled($ident)
            && ($this->SHIControlSelection()[$selection]??false) && @$this->GetIDForIdent($ident)!==false;
    }

    private function UnregisterNativeNumericControl(string $ident): void
    {
        if($this->IsRetainedLegacySHIControl($ident)) $this->DisableAction($ident);
        else $this->UnregisterVariable($ident);
    }

    private function SHIControlEnabled(array $point): bool
    {
        return $this->SHIControlSelection()[$point['selection']]??false;
    }

    private function SyncSHIControlVariables(bool $removeUnselected=false): void
    {
        $writes=$this->SHIWritingEnabled() && $this->ReadPropertyBoolean('InstanceStatus') && $this->InterfaceSupport('modbus')!==false;
        $pending=$this->PendingSHIWrite();
        $selected=$this->SHIControlSelection();
        foreach($this->SHICatalog() as $point) {
            if($point['bank']!=='holding') continue;
            $enabled=$selected[$point['selection']] ?? null;
            if(!$enabled) {
                if($removeUnselected && $enabled === false) $this->DeleteVariableIfExists($point['ident']);
                elseif(@$this->GetIDForIdent($point['ident'])!==false) $this->DisableAction($point['ident']);
                continue;
            }
            $this->EnsureSHIVariable($point);
            if(($pending['ident']??null)===$point['ident']) continue;
            $reading=$writes?$this->GetSHIVisualizationPoint($point['ident']):null;
            if($reading!==null) {
                $this->SetValueIfChanged($point['ident'],$reading['value']);
                $permission=$this->SHIControlPermission($point);
                if($permission===true) $this->EnableAction($point['ident']);
                else $this->DisableAction($point['ident']);
            } else $this->DisableAction($point['ident']);
        }
    }

    /** Selecting an independent SHI control enables that control, never a native Java write route. */
    private function SHIWritingEnabled(): bool
    {
        return $this->ReadPropertyString('CommunicationMode')==='modbus' || in_array(true,$this->SHIControlSelection(),true);
    }

    private function UsesModbusWrite(string $ident): bool
    {
        if(!$this->SHIWritingEnabled()) return false;
        return $this->SupportsModbusWrite($ident);
    }

    private function SupportsModbusWrite(string $ident): bool
    {
        foreach(self::SHI_REGISTERS as $point) if($point['bank']==='holding' && $point['ident']===$ident) return true;
        return false;
    }
}
