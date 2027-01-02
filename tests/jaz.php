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
foreach (['ID 257','ID 268','ID 110310','ID 151 + 152','JAZAnnualReset',$stamp,'"confirm"','WPLUX_reset_jaz'] as $text) {
    check(str_contains($json, $text), 'Missing JAZ form field '.$text);
}
echo "PASS manual reset date without readings, confirmation and internal IDs\n";

$empty = new Luxtronik();
foreach (['kwin','kwhin','kwhout'] as $field) $empty->properties[$field] = 1;
$empty->ApplyChanges();
check(isset(invoke($empty,'WebRequestedDefinitions')['SHI_Elektrische_Energie_Gesamt']), 'Empty selection blocked internal electricity');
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
check(GetValue($factor) == 7 && !isset(invoke($empty,'WebRequestedDefinitions')['SHI_Elektrische_Energie_Gesamt']), 'Missing meter replaced');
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
