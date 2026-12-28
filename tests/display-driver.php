<?php
// Test driver for display.py. Only an ephemeral loopback peer is allowed.
if (PHP_SAPI !== 'cli' || $argc !== 3) exit;
require __DIR__.'/regression.php';
function IPS_RunScriptText(string $script): bool
{
    check($script === 'WPLUX_RunDisplaySession('.$GLOBALS['m']->InstanceID.');', 'Unexpected worker');
    $GLOBALS['startWorker'] = true;
    return true;
}
class LocalDisplayModule extends Luxtronik
{
    public int $testPort;
    private ?string $screen = null;
    protected function UpdateVisualizationValue(mixed $data): bool
    {
        parent::UpdateVisualizationValue($data);
        if ($GLOBALS['argv'][2] === 'stream') {
            // Pair the next stream event with a screen request for the blocking CLI harness.
            $reply = json_decode($data, true);
            $request = json_decode($this->GetBuffer('DisplayRequest'), true);
            if (($request['action'] ?? '') === 'screen' && isset($reply['sent'])) {
                $this->screen = $reply['id'];
                return true;
            }
            if ($this->screen !== null) {
                $reply['streamID'] = $reply['id'];
                $reply['id'] = $this->screen;
                $this->screen = null;
                $data = json_encode($reply);
            }
            echo $data.PHP_EOL;
            fflush(STDOUT);
            if (!isset(json_decode($data,true)['error'])) {
                // The next browser request arrives while this worker owns the socket.
                $line = fgets(STDIN);
                if ($line === false) $this->SetBuffer('DisplayRequest', '');
                else $this->RequestAction('ControllerDisplay', trim($line));
            }
        } else {
            $this->SetBuffer('DisplayRequest', '');
        }
        return true;
    }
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
if ($argv[2] === 'push') {
    $client = new LuxtronikWebEEVClient('127.0.0.1', $m->testPort);
    $client->openDisplay($m->properties['WebSocketPassword']);
    $client->refreshDisplay('right');
    $frames = [];
    $until = microtime(true) + 2;
    while (count($frames) < 2 && microtime(true) < $until) {
        $frame = $client->pollDisplay();
        if ($frame !== null) $frames[] = $frame;
    }
    $client->closeDisplay();
    echo json_encode($frames, JSON_THROW_ON_ERROR);
    exit;
}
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
if ($argv[2] === 'busy') $m->buffers['DisplayRequest'] = json_encode(['session'=>'other','until'=>microtime(true)+6]);
$line = fgets(STDIN);
if ($line !== false) $m->RequestAction('ControllerDisplay', trim($line));
if (!empty($startWorker)) $m->RunDisplaySession();
check(!$m->errors && !$m->writes, 'Unexpected side effect');
if ($argv[2] !== 'stream') echo json_encode($m->updates, JSON_THROW_ON_ERROR);
