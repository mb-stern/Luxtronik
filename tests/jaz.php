<?php
// Run with php tests/jaz.php. No device or archive required.
require __DIR__ . '/regression.php';

function jazSample(Luxtronik $m, ?float $energy, float $heat, float $water): void
{
    invoke($m, 'StoreVisualizationPoints', [151=>$heat, 152=>$water]);
    $m->buffers['WebEEVCache'] = json_encode([
        'source'=>invoke($m, 'WebEEVSourceKey'), 'updatedAt'=>time(),
        'values'=>$energy === null ? [] : invoke($m, 'MapWebSnapshot', ['groups'=>[[
            'name'=>'Leistungsaufnahme', 'fields'=>[
                ['id'=>'h', 'name'=>'Heizung', 'raw'=>$energy.' kWh'],
                ['id'=>'w', 'name'=>'Warmwasser', 'raw'=>'0 kWh'],
                ['id'=>'total', 'name'=>'Gesamt', 'raw'=>'7777 kWh']
            ]
        ]]])
    ]);
    invoke($m, 'RefreshDerivedMeasurements');
}

$m = new Luxtronik();
$m->ApplyChanges();
$request=invoke($m, 'WebRequestedDefinitions');
check(isset($request['SHI_Elektrische_Energie_Heizung'],$request['SHI_Elektrische_Energie_Warmwasser'])
    && !isset($request['SHI_Elektrische_Energie_Gesamt']), 'Wrong internal requests');
jazSample($m, null, 350, 50);
check(@$m->GetIDForIdent('jazfaktor') === false, 'Invented JAZ without a meter');
jazSample($m, 100, 350, 50);
$id = $m->GetIDForIdent('jazfaktor');
check($id && $m->attributes['start_kwh_in'] == 100 && $m->attributes['start_value_out'] == 400, 'Missing paired baseline');
check(str_contains(invoke($m,'JAZPeriodCaption'), 'noch kein volles Jahr'), 'Partial year label missing');
jazSample($m, 110, 380, 55);
check(GetValue($id) == 3.5, 'Incorrect internal JAZ');
foreach ([null, 0, -1, 90] as $bad) jazSample($m, $bad, 400, 55);
check(GetValue($id) == 3.5, 'Bad input overwrote result');
echo "PASS internal WebSocket JAZ and missing values\n";

$owner = new Luxtronik();
$owner->RegisterVariableFloat('meter', 'Strom');
$meter = $owner->GetIDForIdent('meter');
$GLOBALS['testVariables'][$meter]['value'] = 800.0;
$m->properties['kwhin'] = $meter;
jazSample($m, 120, 395, 55);
check($m->attributes['start_kwh_in'] == 800 && $m->attributes['start_value_out'] == 450, 'External meter not preferred');
check(!isset(invoke($m,'WebRequestedDefinitions')['SHI_Elektrische_Energie_Heizung']), 'Unnecessary internal request');
$GLOBALS['testVariables'][$meter]['value'] = 810.0;
jazSample($m, 125, 425, 55);
check(GetValue($id) == 3, 'External consumption ignored');
$m->properties['kwhin'] = 999999;
jazSample($m, 130, 435, 55);
check(GetValue($id) == 3 && $m->attributes['start_kwh_in'] == 800, 'Unavailable meter triggered fallback');
$m->properties['kwhin'] = 0;
$m->buffers['WebEEVCache'] = '';
$m->ApplyChanges();
check($m->GetIDForIdent('jazfaktor') === $id && GetValue($id) == 3, 'Lost object while waiting for internal meter');
jazSample($m, 130, 435, 55);
check($m->attributes['start_kwh_in'] == 130 && $m->attributes['start_value_out'] == 490 && GetValue($id) == 0, 'Mixed meter baselines');
jazSample($m, 135, 455, 55);
check(GetValue($id) == 4, 'Internal counter did not restart');
$m->reset_jaz();
jazSample($m, 138, 465, 55);
check($m->attributes['start_kwh_in'] == 138 && $m->attributes['start_value_out'] == 520, 'Reset did not synchronize');
echo "PASS external priority, outage, changeover and manual reset\n";

$old = new Luxtronik();
$old->properties['kwhin'] = $meter;
$old->attributes['start_kwh_in'] = 800.0;
$old->attributes['start_value_out'] = 450.0;
$old->ApplyChanges();
jazSample($old, 120, 425, 55);
check(GetValue($old->GetIDForIdent('jazfaktor')) == 3 && $old->attributes['JAZSince'] === 0, 'Legacy start values lost or date invented');
$old->properties['kwhout'] = 999999;
jazSample($old, 125, 450, 55);
check($old->attributes['start_value_out'] == 450, 'Missing external heat meter silently replaced');
echo "PASS existing external baseline and heat meter priority\n";

$mb = new Luxtronik();
$mb->properties['IDListe'] = '[{"id":110312,"enabled":false,"preferredSource":"modbus"},{"id":110314,"enabled":false,"preferredSource":"modbus"}]';
foreach ([100, 110] as $counter) {
    $mb->buffers['SHICache'] = json_encode(['source'=>invoke($mb, 'VisualizationSourceKey'),
        'points'=>['input:10312'=>['value'=>$counter-10],'input:10314'=>['value'=>10]], 'updatedAt'=>time()]);
    jazSample($mb, 2*$counter, 3*$counter, 50);
}
check(GetValue($mb->GetIDForIdent('jazfaktor')) == 1.5, 'Disabled Modbus preference displaced WebSocket');
$form = json_decode($mb->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
check(str_contains(json_encode($form), 'noch kein volles Jahr'), 'Period absent from form');
echo "PASS independent WebSocket source and period in form\n";

$year = (int)date('Y');
$annual = new Luxtronik();
$annual->ApplyChanges();
check($annual->properties['JAZAnnualReset'] === false, 'Annual reset enabled by default');
jazSample($annual, 100, 350, 50);
jazSample($annual, 110, 380, 55);
$annualID = $annual->GetIDForIdent('jazfaktor');
check($annual->attributes['JAZLastReset'] === 0, 'Initial baseline counted as reset');
$annual->properties['JAZAnnualReset'] = true;
$annual->ApplyChanges();
check($annual->attributes['JAZNextResetYear'] === $year + 1 && GetValue($annualID) == 3.5, 'Enabling reset lost current period');
// Simulate a persisted deadline reached while the device was offline.
$annual->attributes['JAZNextResetYear'] = $year;
jazSample($annual, null, 390, 55);
$annual->ApplyChanges();
check($annual->attributes['JAZNextResetYear'] === $year && GetValue($annualID) == 3.5, 'Outage consumed pending reset');
jazSample($annual, 120, 400, 60);
check($annual->attributes['JAZNextResetYear'] === $year + 1 && GetValue($annualID) == 0, 'Missing annual reset');
check($annual->attributes['JAZLastReset'] > 0 && $annual->attributes['JAZLastReset'] === $annual->attributes['JAZSince'], 'Wrong reset timestamp');
jazSample($annual, 130, 430, 60);
check(GetValue($annualID) == 3, 'Repeated reset or wrong new baseline');
$annual->properties['JAZAnnualReset'] = false;
$annual->ApplyChanges();
check($annual->attributes['JAZNextResetYear'] === 0 && GetValue($annualID) == 3, 'Disabling reset changed baseline');
echo "PASS annual reset opt-in, restart, outage, single reset and disable\n";

$annual->attributes['JAZLastReset'] = 0;
jazSample($annual, null, 430, 60);
$annual->reset_jaz();
$stamp = date('d.m.Y H:i:s', $annual->attributes['JAZLastReset']);
check($annual->attributes['JAZLastReset'] > 0 && $annual->attributes['JAZSince'] === 0, 'Manual reset timestamp missing');
check(in_array(['JAZResetInfo','caption','Letzter JAZ-Reset: '.$stamp], $annual->formUpdates, true), 'Reset label not updated');
$json = $annual->GetConfigurationForm();
foreach (['ID 257','ID 268','ID 110312 + 110314','ID 151 + 152','JAZAnnualReset',$stamp,'"confirm"','WPLUX_reset_jaz'] as $text) {
    check(str_contains($json, $text), 'Missing JAZ form field '.$text);
}
echo "PASS manual reset date without readings, confirmation and internal IDs\n";

$empty = new Luxtronik();
foreach (['kwin','kwhin','kwhout'] as $field) $empty->properties[$field] = 1;
$empty->ApplyChanges();
check(isset(invoke($empty,'WebRequestedDefinitions')['SHI_Elektrische_Energie_Heizung']), 'Empty selection blocked internal electricity');
jazSample($empty, 100, 350, 50);
$factor = $empty->GetIDForIdent('jazfaktor');
$baseline = $empty->attributes['JAZMeters'];
check($empty->attributes['start_value_out'] == 400, 'Empty heat selection blocked 151 + 152');
foreach (['kwin','kwhin','kwhout'] as $field) {
    check($empty->properties[$field] === 1, 'Stored selection rewritten');
    $empty->properties[$field] = 0;
}
jazSample($empty, 110, 380, 55);
check($empty->attributes['JAZMeters'] === $baseline && GetValue($factor) == 3.5, 'Equivalent empty selections restarted JAZ');
foreach (['kwin','kwhin','kwhout'] as $field) $empty->properties[$field] = 1;
invoke($empty,'StoreVisualizationPoints',[257=>8.0,268=>2000.0,151=>410,152=>60,154=>0]);
invoke($empty,'RefreshDerivedMeasurements');
check(GetValue($empty->GetIDForIdent('copfaktor')) == 4, 'Empty power selection blocked internal COP');
check(GetValue($factor) == 7 && $empty->GetIDForIdent('jazfaktor') === $factor, 'JAZ used 154 or lost object');
$empty->properties['kwhin'] = 999999;
jazSample($empty, 120, 420, 65);
check(GetValue($factor) == 7 && !isset(invoke($empty,'WebRequestedDefinitions')['SHI_Elektrische_Energie_Heizung']), 'Missing meter replaced');
echo "PASS empty selections 0/1, COP 268, JAZ 151 + 152 without 154, preserved meter and object\n";

$guard = new Luxtronik();
$guard->properties['JAZAnnualReset'] = true;
$guard->ApplyChanges();
jazSample($guard, 100, 200, 0);
jazSample($guard, 110, 240, 0);
$guardID = $guard->GetIDForIdent('jazfaktor');
check(GetValue($guardID) == 4, 'Unused hot water counter blocked heating-only JAZ');
jazSample($guard, 120, 260, 10);
check(GetValue($guardID) == 3.5, 'Hot water activation missing');
jazSample($guard, 130, 300, 0);
check(GetValue($guardID) == 3.5, 'Transient hot water zero distorted the sum');
$guard->attributes['JAZNextResetYear'] = $year;
foreach ([[0,310,20],[140,0,20],[140,310,0]] as $badPair) {
    jazSample($guard, ...$badPair);
    check($guard->attributes['JAZNextResetYear'] === $year && GetValue($guardID) == 3.5, 'Zero consumed pending annual reset');
}
jazSample($guard, 140, 310, 20);
check($guard->attributes['start_value_out'] == 330 && GetValue($guardID) == 0, 'Valid pair did not resume annual reset');
echo "PASS zero electricity, individual heat counter dropouts and heating-only operation\n";

// Live measurements and the rendered results must work with no published inputs.
foreach (['legacy','websocket','modbus'] as $source) {
    $m = new Luxtronik();
    $m->properties['IPAddress'] = '192.0.2.55';
    $m->properties['IDListe'] = json_encode(array_map(static fn($i)=>[
        'id'=>$i, 'enabled'=>false, 'preferredSource'=>in_array($i,[110312,110314],true) ? $source : 'java'
    ], [151,152,257,268,110312,110314]));
    if ($source === 'legacy') {
        $m->properties['kwhin'] = $meter;
        invoke($m,'RememberFirmwareString','3.80.0');
        check(!in_array('websocket',invoke($m,'MeasurementSources',151),true), 'Legacy fixture supports WebSocket');
    }
    $needed = invoke($m,'RequiredMeasurements',true);
    check(isset($needed[151],$needed[152],$needed[257],$needed[268]), 'Disabled objects suppressed internal inputs');
    if ($source === 'modbus') check(!isset($needed[110312],$needed[110314]), 'Disabled preference forced Modbus prefetch');
    foreach ([100,110] as $counter) {
        $GLOBALS['testVariables'][$meter]['value'] = (float)$counter;
        if ($source === 'modbus') {
            $m->buffers['SHICache'] = json_encode(['source'=>invoke($m,'VisualizationSourceKey'),
                'points'=>['input:10312'=>['value'=>$counter-10],'input:10314'=>['value'=>10]],'updatedAt'=>time()]);
        } elseif ($source === 'websocket') {
            $m->buffers['WebEEVCache'] = json_encode(['source'=>invoke($m,'WebEEVSourceKey'),'updatedAt'=>time(),
                'values'=>['SHI_Elektrische_Energie_Heizung'=>['value'=>$counter-10,'unit'=>'kWh','webId'=>'h'],
                    'SHI_Elektrische_Energie_Warmwasser'=>['value'=>10,'unit'=>'kWh','webId'=>'w']]]);
        }
        invoke($m,'StoreVisualizationPoints',[151=>3*$counter,152=>20,257=>8,268=>2000,15=>5]);
        invoke($m,'RefreshDerivedMeasurements');
    }
    foreach ([151,152,257,268,110312,110314] as $n) check(@$m->GetIDForIdent(invoke($m,'MeasurementIdent',$n))===false, 'Unexpected object '.$n);
    $jid=$m->GetIDForIdent('jazfaktor');
    $GLOBALS['testVariables'][$jid]['value']=99.0;
    check(invoke($m,'BuildVisualizationData')['computedJAZ']['value']==3, 'Tile used overwritten output');
    unset($GLOBALS['testVariables'][$jid]);
    $data=invoke($m,'BuildVisualizationData');
    check($data['computedCOP']['value']==4 && $data['computedJAZ']['value']==3 && $data['outdoorTemperature']['value']==5, 'Missing internal values for '.$source);
    $m->RegisterVariableFloat('Aussentemperatur','Stale');
    invoke($m,'StoreVisualizationPoints',[]);
    check(!isset(invoke($m,'BuildVisualizationData')['outdoorTemperature']), 'Stale object used for live tile');
}
echo "PASS Java-only heat pump with external meter, WebSocket and Modbus, live tile without measurement or result objects\n";

function splitSample(Luxtronik $m, float $heat, float $water, float $heatingIn, ?float $waterIn, float $cooling): void
{
    invoke($m,'StoreVisualizationPoints',[151=>$heat,152=>$water,154=>$heat+$water+$cooling]);
    $fields=[];
    foreach (['Heizung'=>$heatingIn,'Warmwasser'=>$waterIn,'Kühlung'=>$cooling,'Gesamt'=>$heatingIn+$waterIn+$cooling] as $name=>$v) {
        if ($v!==null) $fields[]=['id'=>'field'.count($fields),'name'=>$name,'raw'=>$v.' kWh'];
    }
    $m->buffers['WebEEVCache']=json_encode(['source'=>invoke($m,'WebEEVSourceKey'),'updatedAt'=>time(),
        'values'=>invoke($m,'MapWebSnapshot',['groups'=>[['name'=>'Leistungsaufnahme','fields'=>$fields]]])]);
    invoke($m,'RefreshDerivedMeasurements');
}

$split = new Luxtronik();
$split->RegisterVariableFloat('jazfaktor','Meine JAZ');
$sid=$split->GetIDForIdent('jazfaktor');
$GLOBALS['testVariables'][$sid]['value']=3.8;
$split->attributes['JAZMeters']=json_encode(['internal:110310',0,$split->properties['IPAddress']]);
$split->attributes['start_kwh_in']=300.0;
$split->attributes['start_value_out']=55000.0;
splitSample($split,47698.7,8581.9,321.3,null,100);
check(GetValue($sid)==3.8 && $split->attributes['start_kwh_in']==300, 'Incomplete split readings consumed old period');
splitSample($split,47698.7,8581.9,321.3,44.2,100);
check(GetValue($sid)==0 && $split->attributes['start_kwh_in']==365.5 && IPS_GetName($sid)==='Meine JAZ', 'Total baseline reused or object changed');
splitSample($split,47698.7,8582.2,321.3,44.3,500);
check(GetValue($sid)==3, 'Hot water or cooling distorted JAZ');
splitSample($split,47702.7,8582.2,322.3,44.3,800);
check(GetValue($sid)==3.9, 'Both circuits must contribute');
foreach ([[0,44.4],[323,0],[324,null]] as [$h,$w]) {
    splitSample($split,47800,8600,$h,$w,900);
    check(GetValue($sid)==3.9, 'A missing or zero component changed JAZ');
}
splitSample($split,47702.7,8582.2,322.3,44.3,1100);
check(GetValue($sid)==3.9, 'Cooling alone changed JAZ');
echo "PASS split counter migration, both heating modes, cooling excluded and partial outage\n";

$owner->RegisterVariableFloat('thermal','Wärme');
$thermal=$owner->GetIDForIdent('thermal');
$split->properties['kwhout']=$thermal;
$GLOBALS['testVariables'][$thermal]['value']=500;
splitSample($split,100,100,330,50,1);
$GLOBALS['testVariables'][$thermal]['value']=510;
splitSample($split,200,200,331,51,20);
check(GetValue($sid)==5,'External heat meter lost priority');
$split->properties['kwhin']=$meter;
$GLOBALS['testVariables'][$meter]['value']=100;
splitSample($split,100,100,0,null,0);
$GLOBALS['testVariables'][$meter]['value']=102;
$GLOBALS['testVariables'][$thermal]['value']=518;
splitSample($split,100,100,0,null,0);
check(GetValue($sid)==4,'External meters require internal sources');
echo "PASS independent external heat and electricity overrides\n";

$offline = new Luxtronik();
invoke($offline,'RememberFirmwareString','3.80.0');
jazSample($offline,null,350,50);
check(str_contains(invoke($offline,'JAZPeriodCaption'),'externen Stromzähler'), 'Missing Java-only notice');
check(invoke($offline,'MeasurementSources',110312)===[] && invoke($offline,'MeasurementSources',110314)===[], 'Unsupported legacy source');
$offline->properties['kwhin']=$meter;
jazSample($offline,null,350,50);
invoke($offline,'StoreVisualizationPoints',[151=>350]);
invoke($offline,'RefreshDerivedMeasurements');
check(str_contains(end($offline->formUpdates)[2],'151 + 152'), 'Missing heat notice was not sent');
jazSample($offline,null,350,50);
check(str_contains(end($offline->formUpdates)[2],'Arbeitszahl seit'), 'Notice not cleared after recovery');
echo "PASS missing internal readings, Java-only hint and automatic recovery\n";

// The same readings must give identical results with an empty list, inactive
// preferences or active objects deliberately fed different protocol values.
foreach (['empty', 'disabled', 'published'] as $selection) {
    $m = new Luxtronik();
    $m->properties['IPAddress'] = '192.0.2.55';
    $m->properties['MeasurementBulkSource'] = 'modbus';
    $m->properties['IDListe'] = $selection === 'empty' ? '[]' : json_encode(array_map(
        static fn($id)=>['id'=>$id, 'enabled'=>$selection === 'published',
            'preferredSource'=>$id < 200 ? 'java' : 'modbus'],
        [151,152,257,268,110312,110314]));
    foreach ([0,1] as $step) {
        invoke($m,'StoreVisualizationPoints',[151=>300+4*$step,152=>50,257=>8,268=>2000]);
        $m->buffers['SHICache'] = json_encode(['source'=>invoke($m,'VisualizationSourceKey'),
            'points'=>['input:10312'=>['value'=>80+2*$step],'input:10314'=>['value'=>10],
                'input:10300'=>['value'=>6],'input:10301'=>['value'=>3000]], 'updatedAt'=>time()]);
        $requested = invoke($m,'WebRequestedDefinitions');
        check(isset($requested[invoke($m,'MeasurementIdent',110312)], $requested[invoke($m,'MeasurementIdent',110314)]),
            'Modbus preference suppressed internal WebSocket request');
        check(isset($requested[invoke($m,'MeasurementIdent',151)], $requested[invoke($m,'MeasurementIdent',152)]),
            'Wrong WebSocket demand for Java heat counter');
        $values = [];
        foreach ([151=>500+9*$step,152=>20,110312=>90+$step,110314=>10] as $id=>$value) {
            $values[invoke($m,'MeasurementIdent',$id)] = ['value'=>$value,'unit'=>'kWh','webId'=>(string)$id];
        }
        $m->buffers['WebEEVCache'] = json_encode(['source'=>invoke($m,'WebEEVSourceKey'),'updatedAt'=>time(),'values'=>$values]);
        invoke($m,'PublishMeasurements');
        invoke($m,'RefreshDerivedMeasurements');
    }
    $tile = invoke($m,'BuildVisualizationData');
    check($tile['computedCOP']['value']==4 && $tile['computedJAZ']['value']==9, 'Source preference leaked into '.$selection);
    foreach ([151=>304,152=>50,257=>6,268=>3000,110312=>82,110314=>10] as $id=>$expected) {
        $object = @$m->GetIDForIdent(invoke($m,'MeasurementIdent',$id));
        check($selection === 'published' ? ($object && GetValue($object)==$expected) : $object===false, 'Wrong publication for '.$id);
    }
}
echo "PASS competing Java, WebSocket and Modbus values with empty, disabled and active lists\n";

// Resume an existing period after an update with Java below the recorded start.
$m = new Luxtronik();
$m->properties['IPAddress'] = '192.0.2.55';
splitSample($m,47698.7,8583.3,321.3,44.6,0);
$m->attributes['JAZSince'] -= 2400;
$m->attributes['JAZLastReset'] = $m->attributes['JAZSince'] - 840;
$period = array_intersect_key($m->attributes, array_flip([
    'JAZSince','JAZLastReset','JAZMeters','start_kwh_in','start_value_out'
]));
$m->buffers['Efficiency_jazfaktor'] = '';
splitSample($m,47696.3,8585.6,321.3,45.5,0);
$cache = json_decode($m->buffers['WebEEVCache'],true);
$cache['values'] += invoke($m,'MapWebSnapshot',['groups'=>[[
    'name'=>'Wärmemenge','fields'=>[
        ['id'=>'heat','name'=>'Heizung','raw'=>'47698.7 kWh'],
        ['id'=>'water','name'=>'Warmwasser','raw'=>'8586.7 kWh']
    ]
]]]);
$m->buffers['WebEEVCache'] = json_encode($cache);
invoke($m,'RefreshDerivedMeasurements');
check(invoke($m,'BuildVisualizationData')['computedJAZ']['value']==3.8, 'Tile did not resume with 3.4 / 0.9');
foreach ([151,152] as $missing) {
    $partial = $cache;
    unset($partial['values'][invoke($m,'MeasurementIdent',$missing)]);
    $m->buffers['WebEEVCache'] = json_encode($partial);
    check(invoke($m,'JAZCounter',false,false)==56281.9, 'Partial WebSocket pair mixed with Java');
    invoke($m,'RefreshDerivedMeasurements');
    check(invoke($m,'BuildVisualizationData')['computedJAZ']['value']==3.8, 'Lower Java counter displaced valid JAZ');
}
$m->buffers['WebEEVCache'] = json_encode($cache);
invoke($m,'RefreshDerivedMeasurements');
check(invoke($m,'JAZCounter',false,false)==56285.4, 'WebSocket recovery ignored');
check(array_intersect_key($m->attributes,$period)===$period, 'Protocol switch changed JAZ period or baseline');
echo "PASS existing JAZ period, tile recovery and paired fallback for either missing WebSocket counter\n";
