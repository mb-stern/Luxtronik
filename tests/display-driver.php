<?php
// Test driver for display.py. Only an ephemeral loopback peer is allowed.
if (PHP_SAPI !== 'cli' || $argc !== 3) exit;
require __DIR__.'/regression.php';
class LocalDisplayModule extends Luxtronik
{
    public int $testPort;
    protected function NewWebEEVClient(int $TimeoutMs = 2000): LuxtronikWebEEVClient
    {
        return new LuxtronikWebEEVClient('127.0.0.1', $this->testPort, min(1500, $TimeoutMs));
    }
}
$m = new LocalDisplayModule();
$m->properties['IPAddress'] = '127.0.0.1';
$m->properties['WebSocketPassword'] = 'test-only-123';
$m->properties['LuxtronikWebInterfaceURL'] = 'http://example.invalid/';
$m->testPort = (int)$argv[1];
if ($argv[2] === 'read') {
    $client = new LuxtronikWebEEVClient('127.0.0.1', $m->testPort);
    echo json_encode($client->read($m->properties['WebSocketPassword']), JSON_THROW_ON_ERROR);
    exit;
}
if ($argv[2] === 'tile') {
    echo $m->GetVisualizationTile();
    exit;
}
if ($argv[2] === 'disabled') $m->properties['InstanceStatus'] = false;
if ($argv[2] === 'busy') IPS_SemaphoreEnter('WPLUX.WebEEV.'.$m->InstanceID, 1);
$m->RequestAction('ControllerDisplay', stream_get_contents(STDIN));
check(!$m->errors && !$m->writes, 'Unexpected side effect');
echo json_encode($m->updates, JSON_THROW_ON_ERROR);
