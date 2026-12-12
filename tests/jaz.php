<?php
// Run with php tests/jaz.php. No device or archive required.
require __DIR__ . '/regression.php';

function jazSample(Luxtronik $m, ?float $energy, float $heat, float $water): void
{
    invoke($m, 'StoreVisualizationPoints', [151=>$heat, 152=>$water]);
    $m->buffers['WebEEVCache'] = json_encode([
        'source'=>invoke($m, 'WebEEVSourceKey'), 'updatedAt'=>time(),
        'values'=>$energy === null ? [] : invoke($m, 'MapWebSnapshot', ['groups'=>[[
            'name'=>'Leistungsaufnahme', 'fields'=>[['id'=>'test', 'name'=>'Gesamt', 'raw'=>$energy.' kWh']]
        ]]])
    ]);
    invoke($m, 'RefreshDerivedMeasurements');
}

$m = new Luxtronik();
$m->ApplyChanges();
check(isset(invoke($m, 'WebRequestedDefinitions')['SHI_Elektrische_Energie_Gesamt']), 'WebSocket counter missing without SHI');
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
check(!isset(invoke($m,'WebRequestedDefinitions')['SHI_Elektrische_Energie_Gesamt']), 'Unnecessary internal request');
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
$mb->properties['IDListe'] = '[{"id":110310,"enabled":true,"preferredSource":"modbus"}]';
foreach ([100, 110] as $counter) {
    $mb->buffers['SHICache'] = json_encode(['source'=>invoke($mb, 'VisualizationSourceKey'),
        'points'=>['input:10310'=>['value'=>$counter]], 'updatedAt'=>time()]);
    jazSample($mb, 500, 3*$counter, 50);
}
check(GetValue($mb->GetIDForIdent('jazfaktor')) == 3, 'Selected Modbus measurement ignored');
$form = json_decode($mb->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR);
check(str_contains(json_encode($form), 'noch kein volles Jahr'), 'Period absent from form');
echo "PASS selected Modbus source and period in form\n";
