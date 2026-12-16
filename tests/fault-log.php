<?php
// php tests/fault-log.php — local Symcon model, no device connection.
require __DIR__ . '/regression.php';

function faultPoll(Luxtronik $m, array $frame): void
{
    invoke($m, 'StoreVisualizationPoints', $frame);
    invoke($m, 'LogControllerFaultChange');
}

$m = new Luxtronik();
$m->properties['IPAddress'] = '192.0.2.1';
$snapshot = ['groups'=>[['name'=>'Fehlerspeicher', 'fields'=>[
    ['id'=>'a','name'=>'16.02.24 14:35:19','raw'=>'Max. Aussentemp. (718)'],
    ['id'=>'b','name'=>'16.02.24 14:27:33','raw'=>"Fühler\nAussentemp. (711)"]
]]]];
$m->buffers['WebEEVCache'] = json_encode(['source'=>invoke($m,'WebEEVSourceKey'), 'updatedAt'=>time(),
    'discovery'=>$snapshot, 'values'=>invoke($m,'MapWebSnapshot',$snapshot)]);
faultPoll($m, [117=>0,100=>718]);
faultPoll($m, [100=>718]);
check($m->logEntries === [], 'Startup replayed history');
faultPoll($m, [117=>3,100=>711]);
faultPoll($m, [117=>3,100=>711]);
faultPoll($m, []);
faultPoll($m, [117=>3]);
check($m->logEntries === [[KL_ERROR,'Störung 711 – Fühler Aussentemp.']], 'Duplicate, wrong code or multiline description');
echo "PASS history ignored, matching description, repeated and missing data\n";

$next = new Luxtronik();
$next->properties = $m->properties;
$next->attributes = $m->attributes;
faultPoll($next, [117=>3,100=>711]);
check($next->logEntries === [], 'Reload duplicated active fault');
faultPoll($next, [117=>3,100=>715]);
faultPoll($next, [117=>0,100=>715]);
faultPoll($next, [117=>0,100=>715]);
faultPoll($next, [117=>3,100=>715]);
check($next->logEntries === [[KL_ERROR,'Störung 715'],[KL_MESSAGE,'Störung 715 behoben'],[KL_ERROR,'Störung 715']], 'Transition or recurrence lost');
echo "PASS persistent state, code change, recovery and recurrence\n";

$m = new Luxtronik();
faultPoll($m, [117=>3]);
faultPoll($m, [117=>3,100=>718]);
faultPoll($m, [117=>0]);
check($m->logEntries === [[KL_ERROR,'Störung aktiv (Fehlercode nicht verfügbar)'],[KL_MESSAGE,'Störung 718 behoben']], 'Late code duplicated alert');
echo "PASS late code\n";

$m = new Luxtronik();
$source = invoke($m, 'VisualizationSourceKey');
foreach ([711,711,null,0] as $code) {
    $m->buffers['SHICache'] = json_encode(['source'=>$source,'stale'=>$code===null,'points'=>['input:10201'=>['value'=>$code ?? 0]]]);
    faultPoll($m, []);
    if ($code !== 0) check(count($m->logEntries) === 1, 'Premature recovery');
}
check($m->logEntries === [[KL_ERROR,'Störung 711'],[KL_MESSAGE,'Störung 711 behoben']], 'Modbus transition missing');
echo "PASS Modbus fault, connection loss and confirmed recovery\n";
