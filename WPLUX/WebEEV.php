<?php

/** Bounded Lux_WS sessions for information pages and the controller display. */
final class LuxtronikWebEEVClient
{
    private mixed $socket = null;
    private string $buffer = '';
    private float $deadline;
    private array $snapshot = [];
    private const LIMIT = 262144;

    public function __construct(private string $host, private int $port = 8214, private int $timeoutMs = 2000) {}

    public function snapshot(): array { return $this->snapshot; }

    private function login(string $password): DOMDocument
    {
        $this->snapshot=[];
        if (!class_exists('DOMDocument')) throw new RuntimeException('PHP-XML-Erweiterung DOM fehlt.');
        if ((!filter_var($this->host,FILTER_VALIDATE_IP) && !filter_var($this->host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME))
            || in_array($this->host,['','0.0.0.0','::'],true) || $this->port < 1 || $this->port > 65535
            || $this->timeoutMs < 100 || $this->timeoutMs > 5000) throw new InvalidArgumentException('Ungültige EEV-Verbindungseinstellungen.');
        if (strlen($password)>256 || preg_match('/[;\r\n\x00]/',$password)) throw new InvalidArgumentException('Ungültiges Webinterface-Passwort.');
        $this->deadline = microtime(true) + $this->timeoutMs / 1000;
        $host = str_contains($this->host,':') ? '['.$this->host.']' : $this->host;
        $this->socket = @stream_socket_client('tcp://'.$host.':'.$this->port,$error,$message,$this->timeoutMs / 1000);
        if (!is_resource($this->socket)) throw new RuntimeException('WebSocket auf Port '.$this->port.' nicht erreichbar. Webinterface ab Firmware 3.81 und Netzwerkzugriff prüfen.');
        stream_set_blocking($this->socket,false);
        $nonce = base64_encode(random_bytes(16));
        $this->write("GET / HTTP/1.1\r\nHost: {$host}:{$this->port}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$nonce}\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: Lux_WS\r\n\r\n");
        $header = '';
        while (!str_ends_with($header,"\r\n\r\n")) {
            if (strlen($header)>=16384) throw new RuntimeException('EEV-WebSocket-Handshake zu groß.');
            $header .= $this->bytes(1);
        }
        $lines = explode("\r\n",$header);
        if (!preg_match('/^HTTP\/1\.[01] 101(?: |$)/',array_shift($lines))) throw new RuntimeException('EEV-WebSocket-Handshake abgelehnt.');
        $fields = [];
        foreach ($lines as $line) {
            if (!str_contains($line,':')) continue;
            [$name,$value] = explode(':',$line,2);
            $fields[strtolower(trim($name))] = trim($value);
        }
        if (($fields['sec-websocket-accept']??'') !== base64_encode(sha1($nonce.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11',true))
            || strtolower($fields['upgrade']??'') !== 'websocket'
            || !in_array('upgrade',array_map('trim',explode(',',strtolower($fields['connection']??''))),true)
            || (isset($fields['sec-websocket-protocol']) && $fields['sec-websocket-protocol']!=='Lux_WS')) {
            throw new RuntimeException('Ungültige EEV-WebSocket-Handshake-Antwort.');
        }
        $this->frame(1,'LOGIN;'.($password!==''?$password:'0'));
        $this->frame(1,'REFRESH');
        return $this->document('Navigation');
    }

    public function read(string $password, ?array $requestedPages = null): array
    {
        try {
            $navigation = $this->login($password);
            // Only menu descriptors, never raw XML, login data or display contents.
            $navigationItems=[];
            foreach ($navigation->getElementsByTagName('*') as $node) {
                if (strtolower($node->localName)!=='item') continue;
                $entry=['id'=>substr($node->getAttribute('id'),0,128),'name'=>'','readOnly'=>''];
                foreach ($node->childNodes as $child) if ($child instanceof DOMElement) {
                    $key=match(strtolower($child->localName)) {'name'=>'name','readonly'=>'readOnly',default=>null};
                    if($key!==null) $entry[$key]=implode('',array_slice(preg_split('//u',trim($child->textContent),-1,PREG_SPLIT_NO_EMPTY),0,256));
                }
                if($entry['name']!=='') $navigationItems[]=$entry;
                if(count($navigationItems)>=256) break;
            }
            $this->snapshot['navigation']=$navigationItems;
            $information = $this->item($navigation->documentElement,['informationen','information']);
            if ($information===null) throw new RuntimeException('EEV: Informationen fehlt; Webinterface-Anmeldung prüfen.');
            $info = $this->resolve($information);
            $groups=[];$errors=[];$outputs=null;$visited=[];$seenNames=[];$pageCount=0;
            $requestedKeys=$requestedPages===null?null:array_map($this->key(...),$requestedPages);
            $children=function(DOMElement $root):array {
                $result=[];
                foreach($root->childNodes as $node) if($node instanceof DOMElement && $node->localName==='item'
                    && $this->child($node,'name')!==null && $this->child($node,'value')===null) $result[]=$node;
                return $result;
            };
            $wanted=function(DOMElement $menu) use (&$wanted,$requestedKeys,$children):bool {
                if($requestedKeys===null || in_array($this->key($this->child($menu,'name')->textContent),$requestedKeys,true)) return true;
                foreach($children($menu) as $child) if($wanted($child)) return true;
                return false;
            };
            $visit=function(DOMElement $menu,array $path=[],int $depth=0,bool $inherited=false) use (&$visit,&$groups,&$errors,&$outputs,&$visited,&$seenNames,&$pageCount,$requestedKeys,$wanted,$children):void {
                if(!$inherited && !$wanted($menu)) return;
                $name=trim($this->child($menu,'name')->textContent);$id=$menu->getAttribute('id');
                $key=$id!==''?$id:implode('/',[...$path,$name]);
                if(isset($visited[$key])) return;
                $visited[$key]=true;
                try {
                    if($depth>8 || ++$pageCount>64) throw new RuntimeException('Informationsmenü überschreitet die Diagnoselimits.');
                    $root=$this->resolve($menu);$seenNames[$this->key($name)]=true;
                    $submenus=$children($root);$fields=[];
                    foreach($root->getElementsByTagName('item') as $field) if($this->child($field,'value')!==null) {
                        $fields[]=['id'=>$field->getAttribute('id'),'name'=>trim($this->child($field,'name')?->textContent??''),
                            'raw'=>trim($this->child($field,'value')->textContent)];
                    }
                    if($fields!==[] || $submenus===[]) $groups[]=['name'=>$name,'id'=>$id,'path'=>[...$path,$name],'count'=>count($fields),'fields'=>$fields];
                    if(in_array($this->key($name),['ausgänge','ausgaenge','outputs'],true)) $outputs=$root;
                    $selected=$inherited || $requestedKeys===null || in_array($this->key($name),$requestedKeys,true);
                    foreach($submenus as $child) $visit($child,[...$path,$name],$depth+1,$selected);
                } catch(RuntimeException $error) {$errors[]=['name'=>$name,'error'=>$error->getMessage()];}
            };
            $menus=$children($info);
            usort($menus,fn($a,$b)=>(int)!in_array($this->key($this->child($a,'name')->textContent),['ausgänge','ausgaenge','outputs'],true)
                <=>(int)!in_array($this->key($this->child($b,'name')->textContent),['ausgänge','ausgaenge','outputs'],true));
            foreach($menus as $menu) $visit($menu);
            foreach($requestedPages??[] as $page) if(!isset($seenNames[$this->key($page)]))
                $errors[]=['name'=>$page,'error'=>'Benötigte Informationsseite nicht geliefert.'];
            $this->snapshot+=['count'=>array_sum(array_column($groups,'count')),'groups'=>$groups,'errors'=>$errors,'complete'=>$errors===[],
                'fullScan'=>$requestedPages===null,'requestedPages'=>$requestedPages];
            if ($outputs===null) {
                if ($groups!==[]) return [];
                throw new RuntimeException('Keine Informationsseite konnte gelesen werden.');
            }
            $result = [];
            foreach ($outputs->getElementsByTagName('item') as $item) {
                $name = $this->key($this->child($item,'name')?->textContent??'');
                $ident = match ($name) {
                    'eevheizen','eevheating' => 'EEV_Heizen',
                    'eevkühlen','eevkuehlen','eevcooling' => 'EEV_Kuehlen',
                    default => null
                };
                if ($ident===null) continue;
                if (array_key_exists($ident,$result)) throw new RuntimeException('EEV-Bezeichnung mehrfach vorhanden.');
                $raw = trim($this->child($item,'value')?->textContent??'');
                $text = str_replace([',',"\u{00a0}","\u{202f}"],['.',' ',' '],$raw);
                $value = preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*%?$/D',$text,$match) && (float)$match[1]<=100 ? (float)$match[1] : null;
                $result[$ident] = $value===null ? null : ['value'=>$value,'webId'=>$item->getAttribute('id')];
            }
            return array_filter($result,static fn($row)=>$row!==null);
        } finally {
            $this->disconnect();
        }
    }

    private function disconnect(): void
    {
        if (is_resource($this->socket)) fclose($this->socket);
        $this->socket = null;
        $this->buffer = '';
    }

    private string $lcdID = '';
    private bool $lcdPressed = false;

    public function openDisplay(string $password): array
    {
        $navigation = $this->login($password);
        $menus = [];
        foreach ($navigation->getElementsByTagName('*') as $item) {
            if (strtolower($item->localName) !== 'item') continue;
            $id = $item->getAttribute('id');
            if (!preg_match('/^[^\x00-\x20;]{1,128}$/D', $id)) continue;
            $name = '';
            $locked = false;
            foreach ($item->childNodes as $child) {
                if (!$child instanceof DOMElement) continue;
                if (strtolower($child->localName) === 'name') $name = $this->key($child->textContent);
                if (strtolower($child->localName) === 'readonly' && trim($child->textContent) !== '') $locked = true;
            }
            if (!in_array($name, ['fernsteuerung','fernbedienung','remotecontrol','remotedisplay'], true)) continue;
            if ($locked) return ['error'=>'locked'];
            if (count($menus) < 8) $menus[$id] = true;
        }
        foreach ($menus as $id => $_) {
            $this->frame(1, 'GET;'.$id);
            $content = $this->document('Content', true);
            $root = $content->documentElement;
            foreach ($content->getElementsByTagName('*') as $node) {
                if (strtolower($node->localName) === 'readonly' && trim($node->textContent) !== '') return ['error'=>'locked'];
            }
            foreach ($content->getElementsByTagName('*') as $image) {
                if (strtolower($image->localName) !== 'img') continue;
                $parent = $image->parentNode;
                while ($parent instanceof DOMElement && $parent !== $root && strtolower($parent->localName) !== 'item') {
                    $parent = $parent->parentNode;
                }
                if (!$parent instanceof DOMElement || !preg_match('/^[^\x00-\x20;]{1,128}$/D', $parent->getAttribute('id'))) continue;
                $bytes = base64_decode(trim($image->textContent), true);
                if ($bytes === false || strlen($bytes) !== 1280) continue;
                $this->lcdID = $parent->getAttribute('id');
                return ['image'=>base64_encode($bytes), 'format'=>$this->snapshot['format']];
            }
        }
        return ['error'=>$menus ? 'image' : 'missing'];
    }

    public function closeDisplay(): void
    {
        if ($this->lcdPressed) {
            try { $this->refreshDisplay('release'); }
            catch (Throwable) { /* Socket already closed. */ }
        }
        $this->lcdID = '';
        $this->disconnect();
    }

    public function refreshDisplay(string $action): array
    {
        $commands = ['left'=>'MOVE;1','right'=>'MOVE;0','press'=>'MOVE;2','release'=>'MOVE;6','screen'=>'REFRESH'];
        if ($this->lcdID === '' || !isset($commands[$action])) {
            throw new RuntimeException('Keine gültige Displayaktion.');
        }
        $this->deadline = microtime(true) + $this->timeoutMs / 1000;
        $this->frame(1, $commands[$action]);
        if ($action === 'press' || $action === 'release') $this->lcdPressed = $action === 'press';
        return ['sent'=>true];
    }

    // Values can arrive independently of either MOVE or REFRESH.
    public function pollDisplay(): ?array
    {
        if ($this->buffer === '') {
            $read = [$this->socket];
            $write = $except = [];
            $ready = @stream_select($read, $write, $except, 0, 20000);
            if ($ready === false) throw new RuntimeException('Displayverbindung unterbrochen.');
            if (!$ready) return null;
        }
        $this->deadline = microtime(true) + $this->timeoutMs / 1000;
        $values = $this->document('Values', true);
        foreach ($values->getElementsByTagName('*') as $node) {
            if (strtolower($node->localName) === 'readonly' && trim($node->textContent) !== '') return ['error'=>'locked'];
        }
        foreach ($values->getElementsByTagName('*') as $item) {
            if (strtolower($item->localName) !== 'item' || $item->getAttribute('id') !== $this->lcdID) continue;
            foreach ($item->getElementsByTagName('*') as $field) {
                if (!in_array(strtolower($field->localName), ['value','img'], true)) continue;
                $bytes = base64_decode(trim($field->textContent), true);
                if ($bytes === false || strlen($bytes) !== 1280) return ['error'=>'image'];
                return ['image'=>base64_encode($bytes), 'format'=>$this->snapshot['format']];
            }
            break;
        }
        return ['heartbeat'=>true];
    }

    private function child(DOMElement $node,string $name): ?DOMElement
    {
        foreach ($node->childNodes as $child) if ($child instanceof DOMElement && $child->localName===$name) return $child;
        return null;
    }

    private function key(string $name): string
    {
        return preg_replace('/[\s_-]+/u','',strtolower(strtr(trim($name),['Ä'=>'ä','Ö'=>'ö','Ü'=>'ü'])));
    }

    private function item(DOMElement $node,array $names): ?DOMElement
    {
        foreach ($node->getElementsByTagName('item') as $item) {
            if (in_array($this->key($this->child($item,'name')?->textContent??''),$names,true)) return $item;
        }
        return null;
    }

    private function resolve(DOMElement $item): DOMElement
    {
        if ($this->child($item,'item')!==null) return $item;
        $id = $item->getAttribute('id');
        if (!preg_match('/^[^\x00-\x20;]{1,128}$/D',$id)) throw new RuntimeException('Ungültige EEV-Menükennung.');
        $this->frame(1,'GET;'.$id);
        $root = $this->document('Content')->documentElement;
        if ($root->hasAttribute('id') && $root->getAttribute('id')!==$id) throw new RuntimeException('EEV-Antwort gehört zu einem anderen Menü.');
        return $root;
    }

    /** Normalize the firmware's JSON menu tree into the existing read-only XML mapping. */
    private function jsonDocument(string $text): DOMDocument
    {
        try {$message=json_decode($text,false,80,JSON_THROW_ON_ERROR);}
        catch(JsonException $error) {throw new RuntimeException('Ungültige WebSocket-JSON-Antwort.',0,$error);}
        if(!$message instanceof stdClass || !is_string($message->type??null)
            || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,31}$/D',$message->type)) {
            throw new RuntimeException('Ungültiger WebSocket-JSON-Nachrichtentyp.');
        }
        $document=new DOMDocument();
        $root=$document->createElement($message->type);$document->appendChild($root);
        $remaining=4096;
        $append=function(DOMElement $parent,mixed $node,int $depth=0) use (&$append,&$remaining,$document):void {
            if(!$node instanceof stdClass || $depth>32 || --$remaining<0) throw new RuntimeException('Ungültige WebSocket-JSON-Menüstruktur.');
            if(property_exists($node,'id')) {
                if(!is_string($node->id)) throw new RuntimeException('Ungültige WebSocket-JSON-Kennung.');
                $parent->setAttribute('id',$node->id);
            }
            foreach(['name','value','readOnly'] as $name) {
                $value=$node->$name??null;
                if($value===null) continue;
                if(!is_scalar($value) || (is_float($value) && !is_finite($value)) || ($name==='readOnly' && !is_bool($value))) {
                    throw new RuntimeException('Ungültiges WebSocket-JSON-Feld.');
                }
                $field=$document->createElement($name);
                $field->appendChild($document->createTextNode($name==='readOnly'?($value?'1':''):(is_bool($value)?($value?'true':'false'):(string)$value)));
                $parent->appendChild($field);
            }
            if(property_exists($node,'items')) {
                if(!is_array($node->items)) throw new RuntimeException('Ungültige WebSocket-JSON-Menüliste.');
                foreach($node->items as $child) {
                    $item=$document->createElement('item');$parent->appendChild($item);
                    $append($item,$child,$depth+1);
                }
            }
        };
        $append($root,$message);
        if (strcasecmp($message->type,'content') === 0 && isset($message->remote) && is_string($message->remote)) {
            $image = $document->createElement('img');
            $image->appendChild($document->createTextNode($message->remote));
            $root->appendChild($image);
        }
        return $document;
    }

    private function document(string $expected, bool $display = false): DOMDocument
    {
        for ($i=0;$i<32;++$i) {
            $text = $this->message();
            if(trim($text)==='') continue;
            $json = str_starts_with(ltrim($text),'{');
            if ($json) {
                $document = $this->jsonDocument($text);
            } else {
                if (stripos($text,'<!DOCTYPE')!==false || stripos($text,'<!ENTITY')!==false) throw new RuntimeException('Unzulässiger XML-Dokumenttyp.');
                $previous = libxml_use_internal_errors(true);
                try {
                    $document = new DOMDocument();
                    $valid = $document->loadXML($text,LIBXML_NONET);
                } finally {
                    libxml_clear_errors();
                    libxml_use_internal_errors($previous);
                }
                if (!$valid || $document->documentElement===null) throw new RuntimeException('Ungültige EEV-XML-Antwort.');
            }
            // A new navigation invalidates the permission checked before GET.
            if ($display && strcasecmp($document->documentElement->localName, 'Navigation') === 0) {
                throw new RuntimeException('Reglermenü wurde geändert.');
            }
            if (strcasecmp($document->documentElement->localName,$expected)===0) {
                if ($expected==='Navigation') $this->snapshot['format']=$json ? 'json' : 'xml';
                return $document;
            }
        }
        throw new RuntimeException('EEV-Menüantwort fehlt.');
    }

    private function frame(int $opcode,string $payload): void
    {
        $length = strlen($payload);
        $mask = random_bytes(4);
        $header = chr(0x80|$opcode).($length<126?chr(0x80|$length):chr(0xfe).pack('n',$length));
        $this->write($header.$mask.($payload ^ substr(str_repeat($mask,(int)ceil($length/4)),0,$length)));
    }

    private function message(): string
    {
        $message = '';
        $started = false;
        for ($i=0;$i<128;++$i) {
            [$first,$second] = array_values(unpack('C2',$this->bytes(2)));
            $fin = ($first&0x80)!==0;
            $opcode = $first&15;
            $length = $second&127;
            if (($first&0x70)!==0 || ($second&0x80)!==0) throw new RuntimeException('Ungültiger EEV-WebSocket-Frame.');
            if ($length===126) $length=unpack('n',$this->bytes(2))[1];
            elseif ($length===127) {
                $words=array_values(unpack('N2',$this->bytes(8)));
                if ($words[0]!==0) throw new RuntimeException('EEV-WebSocket-Antwort zu groß.');
                $length=$words[1];
            }
            if ($length>self::LIMIT || ($opcode>=8 && (!$fin || $length>125))) throw new RuntimeException('Ungültige EEV-Framegröße.');
            $payload=$this->bytes($length);
            if ($opcode===8) throw new RuntimeException('EEV-WebSocket vom Regler beendet.');
            if ($opcode===9) { $this->frame(10,$payload); continue; }
            if ($opcode===10) continue;
            if (($opcode!==1 || $started) && ($opcode!==0 || !$started)) throw new RuntimeException('Unerwarteter EEV-Nachrichtentyp.');
            $started=true;
            $message.=$payload;
            if (strlen($message)>self::LIMIT) throw new RuntimeException('EEV-Nachricht zu groß.');
            if ($fin) {
                if (preg_match('//u',$message)!==1) throw new RuntimeException('Ungültige EEV-Textkodierung.');
                return $message;
            }
        }
        throw new RuntimeException('EEV-Textantwort unvollständig.');
    }

    private function wait(bool $read): void
    {
        $remaining=$this->deadline-microtime(true);
        if ($remaining<=0) throw new RuntimeException('EEV-WebSocket-Zeitüberschreitung.');
        $readers=$read?[$this->socket]:[];
        $writers=$read?[]:[$this->socket];
        $except=[];
        $ready=@stream_select($readers,$writers,$except,(int)$remaining,(int)(($remaining-(int)$remaining)*1000000));
        if (!$ready) throw new RuntimeException('EEV-WebSocket-Zeitüberschreitung.');
    }

    private function bytes(int $length): string
    {
        while (strlen($this->buffer)<$length) {
            $this->wait(true);
            $part=@fread($this->socket,max(8192,$length-strlen($this->buffer)));
            if ($part===false || $part==='') throw new RuntimeException('EEV-Verbindung unterbrochen.');
            $this->buffer.=$part;
        }
        $value=substr($this->buffer,0,$length);
        $this->buffer=substr($this->buffer,$length);
        return $value;
    }

    private function write(string $data): void
    {
        while ($data!=='') {
            $this->wait(false);
            $written=@fwrite($this->socket,$data);
            if ($written===false || $written===0) throw new RuntimeException('EEV-Leseanfrage konnte nicht gesendet werden.');
            $data=substr($data,$written);
        }
    }
}

trait LuxtronikWebEEV
{
    // Selection IDs refer to existing native Idents, not to WebSocket memory addresses.
    private const WEB_NATIVE_FIELDS = [
        10=>['Temperaturen','Vorlauf','°C'],11=>['Temperaturen','Rücklauf','°C'],12=>['Temperaturen','Rückl.-Soll','°C'],
        13=>['Temperaturen',['Rückl.-Extern','Rücklauf extern','Rücklauf-Extern'],'°C'],
        14=>['Temperaturen','Heissgas','°C'],15=>['Temperaturen','Außentemperatur','°C'],16=>['Temperaturen','Mitteltemperatur','°C'],
        17=>['Temperaturen','Warmwasser-Ist','°C'],18=>['Temperaturen','Warmwasser-Soll','°C'],19=>['Temperaturen','Wärmequelle-Ein','°C'],
        21=>['Temperaturen','Mischkreis1-Vorlauf','°C'],22=>['Temperaturen','Mischkreis1 VL-Soll','°C'],
        24=>['Temperaturen','Mischkreis2-Vorlauf','°C'],25=>['Temperaturen','Mischkreis2 VL-Soll','°C'],
        26=>['Temperaturen','Solarkollektor','°C'],27=>['Temperaturen','Solarspeicher','°C'],28=>['Temperaturen','Externe Energ.Quelle','°C'],
        29=>['Eingänge','ASD','bool'],31=>['Eingänge','EVU','bool'],32=>['Eingänge','HD','bool'],33=>['Eingänge','MOT','bool'],
        37=>['Ausgänge','AV-Abtauventil','bool'],38=>['Ausgänge','BUP','bool'],39=>['Ausgänge','HUP','bool'],
        40=>['Ausgänge','Mischer 1 Auf','bool'],41=>['Ausgänge','Mischer 1 Zu','bool'],43=>['Ausgänge','Ventil.-BOSUP','bool'],44=>['Ausgänge','Verdichter 1','bool'],
        46=>['Ausgänge','ZIP','bool'],47=>['Ausgänge','ZUP','bool'],48=>['Ausgänge','ZWE 1','bool'],50=>['Ausgänge','ZWE 3','bool'],
        51=>['Ausgänge','FUP 2','bool'],52=>['Ausgänge','SLP','bool'],140=>['Ausgänge','FUP 3','bool'],
        56=>['Betriebsstunden',['Betriebsstd. VD1','Betriebstund. VD1'],'h'],57=>['Betriebsstunden','Impulse Verdichter 1','count'],
        60=>['Betriebsstunden','Betriebsstunden ZWE1','h'],63=>['Betriebsstunden','Betriebsstunden WP','h'],
        64=>['Betriebsstunden','Betriebsstunden Heiz.','h'],65=>['Betriebsstunden','Betriebsstunden WW','h'],66=>['Betriebsstunden','Betriebsstunden Kuehl.','h'],
        67=>['Ablaufzeiten','WP Seit','duration'],68=>['Ablaufzeiten','ZWE1 seit','duration'],70=>['Ablaufzeiten','Netzeinschaltv.','duration'],
        71=>['Ablaufzeiten','SSP-Zeit','duration'],73=>['Ablaufzeiten','VD-Stand','duration'],74=>['Ablaufzeiten','HRM-Zeit','duration'],
        75=>['Ablaufzeiten','HRW-Zeit','duration'],76=>['Ablaufzeiten','TDI seit','duration'],77=>['Ablaufzeiten','Sperre WW','duration'],
        79=>['Anlagenstatus','Bivalenz Stufe','stage'],
        151=>['Wärmemenge','Heizung','kWh'],152=>['Wärmemenge','Warmwasser','kWh'],154=>['Wärmemenge','Gesamt','kWh'],
        156=>['Ausgänge','AO 1','V'],157=>['Ausgänge','AO 2','V'],
        176=>['Temperaturen','Ansaug VD','°C'],178=>['Temperaturen','Überhitzung','K'],179=>['Temperaturen','Überhitzung Soll','K'],
        180=>['Eingänge','HD','bar'],181=>['Eingänge','ND','bar'],183=>['Ausgänge','HUP','%'],184=>['Ausgänge','Ventilatordrehzahl','rpm'],
        185=>['Eingänge','EVU 2','bool'],186=>['Eingänge','STB E-Stab','bool'],
        231=>['Ausgänge','Freq. aktuell','rpm'],236=>['Ausgänge','Freq. Sollwert','rpm'],244=>['Temperaturen','Vorlauf max.','°C'],
        249=>['Temperaturen','TFL1','°C'],250=>['Temperaturen','TFL2','°C'],254=>['Eingänge','Durchfluss','l/h'],
        257=>['Anlagenstatus','Heizleistung Ist','kW'],268=>['Anlagenstatus','Leistungsaufnahme','kW']
    ];
    private const WEB_ONLY_POINTS = [
        400001 => ['ident'=>'EEV_Heizen','label'=>'EEV Heizen','field'=>['Ausgänge','EEV Heizen','%'],'type'=>'float','min'=>0,'max'=>100],
        400002 => ['ident'=>'EEV_Kuehlen','label'=>'EEV Kühlen','field'=>['Ausgänge','EEV Kühlen','%'],'type'=>'float','min'=>0,'max'=>100],
        400003 => ['ident'=>'Ventil_BOSUP','label'=>'Ventil.-BOSUP','field'=>['Ausgänge','Ventil.-BOSUP','bool'],'type'=>'bool','profile'=>'~Switch','aliasOf'=>43],
        400004 => ['ident'=>'Analog_Ausgang_21','label'=>'AO 21','field'=>['Ausgänge','AO 21','V'],'type'=>'float','profile'=>'~Volt'],
        400005 => ['ident'=>'Analog_Ausgang_22','label'=>'AO 22','field'=>['Ausgänge','AO 22','V'],'type'=>'float','profile'=>'~Volt'],
        400006 => ['ident'=>'Freigabe_ZWE_Restzeit','label'=>'Freigabe ZWE Restzeit','field'=>['Ablaufzeiten','Freig. ZWE','duration'],'type'=>'string','profile'=>''],
        400007 => ['ident'=>'Freigabe_Kuehlung_Restzeit','label'=>'Freigabe Kühlung Restzeit','field'=>['Ablaufzeiten','Freigabe Kühlung','duration'],'type'=>'string','profile'=>''],
        400008 => ['ident'=>'Durchschnittliche_Laufzeit_Verdichter_1','label'=>'Laufzeit Ø Verdichter 1','field'=>['Betriebsstunden','Laufzeit Ø VD1','durationHM'],'type'=>'string','profile'=>''],
        400009 => ['ident'=>'Softwarestand','label'=>'Softwarestand vollständig','field'=>['Anlagenstatus','Softwarestand','text'],'type'=>'string','profile'=>''],
        400010 => ['ident'=>'Softwarestand_HZ_IO','label'=>'Softwarestand HZ/IO','field'=>['Anlagenstatus','HZ/IO','text'],'type'=>'string','profile'=>''],
        400011 => ['ident'=>'Softwarestand_ASB','label'=>'Softwarestand ASB','field'=>['Anlagenstatus','ASB','text'],'type'=>'string','profile'=>''],
        400012 => ['ident'=>'Hardware_Revision_ASB','label'=>'ASB Hardware-Revision','field'=>['Anlagenstatus','ASB HW Revision','text'],'type'=>'string','profile'=>''],
        400013 => ['ident'=>'Softwarestand_Inverter','label'=>'Inverter Softwarestand','field'=>['Anlagenstatus','Inverter SW Version','text'],'type'=>'string','profile'=>''],
        400014 => ['ident'=>'Abtaubedarf','label'=>'Abtaubedarf','field'=>['Anlagenstatus','Abtaubedarf','%'],'type'=>'float','min'=>0,'max'=>100],
        400015 => ['ident'=>'Letzte_Abtauung','label'=>'Letzte Abtauung','field'=>['Anlagenstatus','Letzte Abt.','text'],'type'=>'string','profile'=>''],
        400016 => ['ident'=>'Waermemengenzaehler_Zusatzwaermeerzeuger','label'=>'Wärmemenge Zusatzwärmeerzeuger','field'=>['Wärmemenge','Zus. Wärmeerz','kWh'],'type'=>'float','profile'=>'~Electricity'],
        400017 => ['ident'=>'Waermemengenzaehler_Seit_Datum','label'=>'Wärmemenge seit Regler-Startdatum','field'=>['Wärmemenge','seit:','kWh'],'namePattern'=>'/^seit\s*:/iu','type'=>'float','profile'=>'~Electricity'],
        400018 => ['ident'=>'Waermemengenzaehler_Seit_Reset','label'=>'Wärmemenge seit Regler-Reset','field'=>['Wärmemenge','seit Reset:','kWh'],'type'=>'float','profile'=>'~Electricity'],
        400019 => ['ident'=>'GLT_Art','label'=>'GLT Art','field'=>['GLT','Art','text'],'type'=>'string','profile'=>''],
        400020 => ['ident'=>'Fehlerspeicher_Meldungen','label'=>'Fehlerspeicher Meldungen','field'=>['Fehlerspeicher','Meldungen','fault'],'type'=>'string','profile'=>'']
    ];

    private function WebFieldKey(string $value): string
    {
        $key=preg_replace('/[\s_.-]+/u','',strtolower(strtr(trim($value),['Ä'=>'ä','Ö'=>'ö','Ü'=>'ü','ß'=>'ss'])));
        return str_replace('betriebstunden','betriebsstunden',$key);
    }

    private function WebDefinitions(): array
    {
        $result=self::WEB_ONLY_POINTS;
        $result[110351]=['ident'=>'SHI_Pumpe_Mischkreis_1','label'=>'Pumpe Mischkreis 1','field'=>['Ausgänge','FUP 1','bool'],'type'=>'bool','profile'=>'~Switch','sharedSHI'=>true];
        foreach([110310=>'Gesamt',110312=>'Heizung',110314=>'Warmwasser',110316=>'Kühlung',110318=>'Schwimmbad'] as $id=>$name) {
            $point=$this->SHISelections()[$id];
            $result[$id]=['ident'=>$point['ident'],'label'=>$point['label'],'field'=>['Leistungsaufnahme',$name,'kWh'],
                'type'=>'float','profile'=>'~Electricity','sharedSHI'=>true];
        }
        $point=$this->SHISelections()[110326];
        $result[110326]=['ident'=>$point['ident'],'label'=>$point['label'],'field'=>['Wärmemenge','Kühlung','kWh'],
            'type'=>'float','profile'=>'~Electricity','sharedSHI'=>true];
        foreach(self::WEB_NATIVE_FIELDS as $id=>$field) $result[$id]=['ident'=>self::DATA_POINT_CONFIG[$id]['name'],
            'label'=>self::DATA_POINT_CONFIG[$id]['name'],'field'=>$field,'native'=>$id];
        foreach(range(95,105) as $id) $result[$id]=['ident'=>self::DATA_POINT_CONFIG[$id]['name'],
            'label'=>self::DATA_POINT_CONFIG[$id]['name'],'field'=>['Fehlerspeicher','','fault'],'native'=>$id];
        foreach(range(111,115) as $id) $result[$id]=['ident'=>self::DATA_POINT_CONFIG[$id]['name'],
            'label'=>self::DATA_POINT_CONFIG[$id]['name'],'field'=>['Abschaltungen','','timestamp'],'native'=>$id];
        return $result;
    }

    // V3.92.3 embeds the individual board values in two-span HTML rows.
    // Leave older plain fields intact and prefer explicit fields over embedded ones.
    private function WebBoardFields(array $fields): array
    {
        $labels = [
            'hz/io' => ['revision'=>'HZ/IO'],
            'asb' => ['revision'=>'ASB', 'hwrevision'=>'ASB HW Revision'],
            'inverter' => ['swversion'=>'Inverter SW Version']
        ];
        $plain = $embedded = [];
        foreach ($fields as $field) {
            $board = $this->WebFieldKey($field['name']);
            if (!isset($labels[$board]) || !str_contains($field['raw'], '<')) {
                $plain[] = $field;
                continue;
            }
            $doc = new DOMDocument();
            if (!$doc->loadHTML('<meta charset="UTF-8">'.$field['raw'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) continue;
            foreach ($doc->getElementsByTagName('div') as $line) {
                $spans = $line->getElementsByTagName('span');
                if ($spans->length !== 2) continue;
                $key = $this->WebFieldKey(rtrim(trim($spans->item(0)->textContent), ':'));
                $name = $labels[$board][$key] ?? null;
                $value = trim($spans->item(1)->textContent);
                if ($name !== null && preg_match('/^[a-z0-9._-]+$/iD', $value)) {
                    $embedded[$this->WebFieldKey($name)][] = ['id'=>$field['id'], 'name'=>$name, 'raw'=>$value];
                }
            }
        }
        foreach ($plain as $field) unset($embedded[$this->WebFieldKey($field['name'])]);
        foreach ($embedded as $rows) if (count($rows) === 1) $plain[] = $rows[0];
        return $plain;
    }

    private function MapWebSnapshot(array $snapshot): array
    {
        $values=[];
        foreach ($snapshot['groups'] ?? [] as $index => $group) {
            if ($this->WebFieldKey($group['name']) === 'anlagenstatus') {
                $snapshot['groups'][$index]['fields'] = $this->WebBoardFields($group['fields']);
            }
        }
        foreach($this->WebDefinitions() as $id=>$definition) {
            if(!isset($definition['field'])) continue;
            [$menu,$name,$unit]=$definition['field'];
            if($unit==='timestamp' || $unit==='fault') continue;
            $matches=[];
            foreach($snapshot['groups']??[] as $group) {
                if($this->WebFieldKey($group['name'])!==$this->WebFieldKey($menu)) continue;
                foreach($group['fields'] as $field) {
                    if(isset($definition['namePattern']) ? !preg_match($definition['namePattern'],$field['name'])
                        : !in_array($this->WebFieldKey($field['name']),array_map($this->WebFieldKey(...),(array)$name),true)) continue;
                    $text=str_replace([',',"\u{00a0}","\u{202f}"],['.',' ',' '],trim($field['raw']));
                    $value=null;
                    if($unit==='bool') $value=match(strtolower($text)) {'ein','on'=>true,'aus','off'=>false,default=>null};
                    elseif($unit==='stage') {
                        if (in_array($text,['1','2','3'],true)) $value=(int)$text;
                    }
                    elseif($unit==='text') $value=trim($field['raw'])!==''?trim($field['raw']):null;
                    elseif($unit==='duration' && preg_match('/^(\d+):([0-5]\d):([0-5]\d)$/D',$text,$m)) {
                        $value=isset($definition['native'])?$this->convertValueBasedOnID((int)$m[1]*3600+(int)$m[2]*60+(int)$m[3],$id):((int)$m[1].'h '.(int)$m[2].'m');
                    } elseif($unit==='durationHM' && preg_match('/^(\d+):([0-5]\d)$/D',$text,$m)) {
                        $value=(int)$m[1].'h '.(int)$m[2].'m';
                    } elseif(!in_array($unit,['duration','durationHM','text'],true) && preg_match('/^(-?\d+(?:\.\d+)?)\s*'.($unit==='count'?'':preg_quote($unit,'/')).'$/iD',$text,$m)) {
                        $value=(float)$m[1];
                        if(($definition['type']??self::DATA_POINT_CONFIG[$id]['type'])==='int') $value=(int)$value;
                        if((isset($definition['min']) && $value<$definition['min']) || (isset($definition['max']) && $value>$definition['max'])) $value=null;
                    }
                    if($value!==null) {
                        if($unit==='bool' && isset($definition['native']) && self::DATA_POINT_CONFIG[$id]['type']==='string') $value=(string)(int)$value;
                        $formatted = str_starts_with($unit,'duration') ? (string)$value : $field['raw'];
                        $outputUnit = in_array($unit,['bool','duration','durationHM','count','text','stage'],true) ? '' : $unit;
                        if ($id === 268) {
                            // The controller displays kW, the existing Ident and COP use watts.
                            $value = round($value * 1000, 3);
                            $outputUnit = 'W';
                            $formatted = $value.' W';
                        }
                        $matches[]=['value'=>$value,'webId'=>$field['id'],'formatted'=>$formatted,'unit'=>$outputUnit];
                    }
                }
            }
            if(count($matches)===1) $values[$definition['ident']]=$matches[0];
        }
        return $values+$this->MapWebFaults($snapshot)+$this->MapWebShutdownTimes($snapshot);
    }

    private function WebHistoryTimestamp(string $text): ?int
    {
        if (!preg_match('/^\d{2}\.\d{2}\.\d{2}(?:\d{2})? \d{2}:\d{2}:\d{2}$/D', $text)) return null;
        try {$timezone=new DateTimeZone($this->ReadPropertyString('WebSocketTimezone')?:date_default_timezone_get());}
        catch(Throwable) {return null;}
        $format=strlen($text)===17?'d.m.y H:i:s':'d.m.Y H:i:s';
        $date=DateTimeImmutable::createFromFormat('!'.$format,$text,$timezone);
        return $date!==false && $date->format($format)===$text ? $date->getTimestamp() : null;
    }

    private function MapWebShutdownTimes(array $snapshot): array
    {
        $groups=array_values(array_filter($snapshot['groups']??[],fn($group)=>
            $this->WebFieldKey($group['name'])==='abschaltungen'));
        // Only a complete newest-first history has a verified Java slot mapping.
        if (count($groups)!==1 || count($groups[0]['fields'])!==5) return [];
        $values=[];
        $previous=null;
        foreach (array_values($groups[0]['fields']) as $i=>$field) {
            $timestamp=$this->WebHistoryTimestamp($field['name']);
            if ($timestamp===null || ($previous!==null && $timestamp >= $previous)) return [];
            $previous=$timestamp;
            $values[self::DATA_POINT_CONFIG[115-$i]['name']]=[
                'value'=>$timestamp,'formatted'=>$field['name'],'unit'=>'','webId'=>$field['id']];
        }
        return $values;
    }

    private function WebFaultRows(array $snapshot): ?array
    {
        foreach($snapshot['groups']??[] as $group) {
            if($this->WebFieldKey($group['name'])!==$this->WebFieldKey('Fehlerspeicher')) continue;
            $rows=[];
            foreach($group['fields'] as $field) {
                if(!preg_match('/^\d{2}\.\d{2}\.\d{2}(?:\d{2})? \d{2}:\d{2}:\d{2}$/D',$field['name'])) continue;
                $code=preg_match('/\((\d{3,5})\)\s*$/u',$field['raw'],$match)?(int)$match[1]:null;
                $rows[]=['date'=>$field['name'],'code'=>$code,'text'=>$field['raw'],'webId'=>$field['id']];
            }
            return $group['fields']!==[] && $rows===[]?null:array_slice($rows,0,5);
        }
        return null;
    }

    private function MapWebFaults(array $snapshot): array
    {
        $rows=$this->WebFaultRows($snapshot);
        if($rows===null) return [];
        $values=[];
        foreach(range(0,4) as $i) {
            $row=$rows[$i]??null;
            if($row===null || $row['code']!==null) $values[self::DATA_POINT_CONFIG[100+$i]['name']]=[
                'value'=>(string)($row['code']??0),'formatted'=>(string)($row['code']??0),'unit'=>'','webId'=>$row['webId']??''];
            $timestamp=$row===null?0:$this->WebHistoryTimestamp($row['date']);
            if($timestamp!==null) $values[self::DATA_POINT_CONFIG[95+$i]['name']]=[
                'value'=>$timestamp,'formatted'=>$row['date']??'','unit'=>'','webId'=>$row['webId']??''];
        }
        $values['Anzahl_der_Fehler']=['value'=>(string)count($rows),'formatted'=>(string)count($rows),'unit'=>'','webId'=>''];
        $text=implode("\n",array_map(static fn($row)=>$row['date'].' · '.$row['text'],$rows));
        $values['Fehlerspeicher_Meldungen']=['value'=>$text,'formatted'=>$text,'unit'=>'','webId'=>''];
        return $values;
    }

    private function GetFaultHistoryData(): array
    {
        if($this->GetWebEEVPoint('Fehlerspeicher_Meldungen')!==null) return ['available'=>true,'source'=>'WebSocket',
            'entries'=>$this->WebFaultRows($this->WebEEVCache()['discovery']??[])??[]];
        $rows=[];
        $available=$this->GetCachedVisualizationPoint('Anzahl_der_Fehler')!==null;
        foreach(range(0,4) as $i) {
            $code=$this->GetCachedVisualizationPoint(self::DATA_POINT_CONFIG[100+$i]['name']);
            $time=$this->GetCachedVisualizationPoint(self::DATA_POINT_CONFIG[95+$i]['name']);
            if($code===null || (int)$code['value']===0) continue;
            $rows[]=['date'=>$time!==null && (int)$time['value']>0?date('d.m.y H:i:s',(int)$time['value']):'',
                'code'=>(int)$code['value'],'text'=>'Fehlercode '.(int)$code['value']];
        }
        return ['available'=>$available,'source'=>$available?'Java':null,'entries'=>$rows];
    }

    private function WebEEVSourceKey(): string
    {
        return hash('sha256',json_encode([$this->VisualizationSourceKey(),$this->ReadPropertyString('WebSocketPassword'),$this->ReadPropertyString('WebSocketTimezone')],JSON_THROW_ON_ERROR));
    }

    protected function NewWebEEVClient(int $TimeoutMs = 2000): LuxtronikWebEEVClient
    {
        return new LuxtronikWebEEVClient($this->ReadPropertyString('IPAddress'),8214,$TimeoutMs);
    }

    private function DisplayReply(string $id, array $reply): void
    {
        $this->UpdateVisualizationValue(json_encode(['type'=>'controllerDisplay','id'=>$id] + $reply, JSON_THROW_ON_ERROR));
    }

    private function HandleDisplayAction(mixed $value): void
    {
        if (!is_string($value) || strlen($value) > 256) return;
        $request = json_decode($value, true, 4);
        if (!is_array($request) || count($request) !== 3) return;
        foreach (['id','session'] as $key) {
            if (!is_string($request[$key] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $request[$key])) return;
        }
        $action = $request['action'] ?? null;
        if (!in_array($action, ['open','screen','left','right','press','release','close'], true)) return;
        $id = $request['id'];
        $session = $request['session'];
        $lock = 'WPLUX.DisplayRequest.'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 100)) return;
        try {
            $current = json_decode($this->GetBuffer('DisplayRequest'), true);
            $same = ($current['session'] ?? '') === $session;
            if ($action === 'close') {
                if ($same) $this->SetBuffer('DisplayRequest', '');
                return;
            }
            if (!$this->ReadPropertyBoolean('InstanceStatus') || !$this->DeviceAddressConfigured()
                || $this->InvalidSelectionProperty() !== null || $this->InterfaceSupport('websocket') === false) {
                $this->DisplayReply($id, ['error'=>'disabled']);
                return;
            }
            $alive = ($current['until'] ?? 0) > microtime(true);
            if ($action === 'open' && $alive) {
                $this->DisplayReply($id, ['error'=>'busy']);
                return;
            }
            if ($action !== 'open' && (!$same || !$alive)) {
                $this->DisplayReply($id, ['error'=>'connection']);
                return;
            }
            // One outstanding request per dialog. Never start another login to replay a key.
            $request['until'] = microtime(true) + 6;
            $this->SetBuffer('DisplayRequest', json_encode($request, JSON_THROW_ON_ERROR));
            if ($action === 'open' && !IPS_RunScriptText('WPLUX_RunDisplaySession('.$this->InstanceID.');')) {
                $this->SetBuffer('DisplayRequest', '');
                $this->DisplayReply($id, ['error'=>'connection']);
            }
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** A single background script owns the socket until the dialog closes or stops polling. */
    public function RunDisplaySession(): void
    {
        $lock = 'WPLUX.DisplaySession.'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 500)) return;
        try {
            $this->RunWithInstanceInterface(fn() => $this->ServeDisplay());
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ServeDisplay(): void
    {
        $request = json_decode($this->GetBuffer('DisplayRequest'), true);
        if (($request['action'] ?? '') !== 'open' || $request['until'] <= microtime(true)) return;
        $session = $request['session'];
        $streamID = $request['id'];
        $source = $this->WebEEVSourceKey();
        $client = $this->NewWebEEVClient(3500);
        $last = null;
        try {
            while (true) {
                $request = json_decode($this->GetBuffer('DisplayRequest'), true);
                if (($request['session'] ?? '') !== $session || $request['until'] <= microtime(true)) return;
                if ($request['id'] === $last) {
                    try {
                        $frame = $client->pollDisplay();
                    } catch (Throwable) {
                        $frame = ['error'=>'connection'];
                    }
                    if ($frame !== null) $this->DisplayReply($streamID, $frame);
                    if (isset($frame['error'])) return;
                    continue;
                }
                $last = $request['id'];
                if (!$this->ReadPropertyBoolean('InstanceStatus') || $source !== $this->WebEEVSourceKey()) {
                    $this->DisplayReply($last, ['error'=>'disabled']);
                    return;
                }
                try {
                    $reply = $request['action'] === 'open'
                        ? $client->openDisplay($this->ReadPropertyString('WebSocketPassword'))
                        : $client->refreshDisplay($request['action']);
                } catch (LuxtronikInstanceUnavailable $error) {
                    throw $error;
                } catch (Throwable $error) {
                    $reply = ['error'=>'connection'];
                }
                $this->DisplayReply($last, $reply);
                if (isset($reply['error'])) return;
            }
        } finally {
            $client->closeDisplay();
        }
    }

    private function WebEEVCache(): array
    {
        $cache=json_decode($this->GetBuffer('WebEEVCache'),true);
        return is_array($cache) && ($cache['source']??'')===$this->WebEEVSourceKey() ? $cache : [];
    }

    private function WebInventory(): array
    {
        $inventory=json_decode($this->GetBuffer('WebInventory'),true)??[];
        return ($inventory['source']??'')===$this->WebEEVSourceKey()?$inventory:[];
    }

    private function WebRequestedDefinitions(): array
    {
        $needed=$this->RequiredMeasurements();
        $requested=[];
        foreach($this->WebDefinitions() as $id=>$definition)
            if(isset($needed[$id]) && $this->ShouldReadMeasurement($id,'websocket',$needed[$id])) $requested[$definition['ident']]=$definition;
        return $requested;
    }

    private function UpdateWebEEV(?float $cycleStarted=null): void
    {
        if (!$this->ReadPropertyBoolean('InstanceStatus') || $this->InterfaceSupport('websocket')===false
            || in_array($this->ReadPropertyString('IPAddress'),['','0.0.0.0','::'],true)) return;
        $source=$this->WebEEVSourceKey();
        $requested=$this->WebRequestedDefinitions();
        $idents=array_keys($requested);
        $pages=array_values(array_unique(array_map(static fn($point)=>$point['field'][0],$requested)));
        $cache=$this->WebEEVCache();
        $inventory=$this->WebInventory();
        foreach($inventory['discovery']['groups']??[] as $group) if(in_array($group['name'],$pages,true)) {
            $pages=array_values(array_unique([...$pages,...($group['path']??[])]));
        }
        $discover=time()>=($inventory['nextAttempt']??0);
        $reuse=!empty($cache['error']) || ($cycleStarted===null?microtime(true)<($cache['nextAttempt']??0):($cache['queriedAt']??0)>=$cycleStarted);
        if (!$discover && microtime(true)<($cache['nextAttempt']??0) && $reuse && (!empty($cache['error']) || ($cache['requestedIdents']??null)===$idents)) {
            $cache['values']=array_intersect_key($cache['values']??[],$requested);
            $this->SetBuffer('WebEEVCache',json_encode($cache,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            $this->PublishWebEEV();return;
        }
        $lock='WPLUX.WebEEV.'.$this->InstanceID;
        if (!IPS_SemaphoreEnter($lock,1)) return;
        try {
            $cache=['source'=>$source,'updatedAt'=>time(),'values'=>[],'error'=>null,'requestedIdents'=>$idents];
            try {
                $values=[];
                if($requested!==[] || $discover) {
                    $client=$this->NewWebEEVClient();
                    $values=$client->read($this->ReadPropertyString('WebSocketPassword'),$discover?null:$pages);
                    $cache['discovery']=$client->snapshot();
                    $this->RememberWebFirmware($cache['discovery']);
                    $this->MarkInterfaceSupported('websocket');
                    $values+=$this->MapWebSnapshot($cache['discovery']);
                    if($discover && $source===$this->WebEEVSourceKey()) {
                        $inventory=['source'=>$source,'updatedAt'=>time(),'discovery'=>$cache['discovery'],
                            'mappedCount'=>count($values),'nextAttempt'=>time()+(!empty($cache['discovery']['complete'])?86400:300)];
                        $this->SetBuffer('WebInventory',json_encode($inventory,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
                    }
                } else $cache['discovery']=['count'=>0,'groups'=>[],'errors'=>[],'complete'=>true,'fullScan'=>false,'requestedPages'=>[]];
                $values=array_intersect_key($values,$requested);
                $cache['discovery']['mappedCount']=count($values);
                if ($source!==$this->WebEEVSourceKey()) return;
                $cache['values']=$values;
                if ($values===[] && $requested!==[]) $cache['error']='Keine angeforderten WebSocket-Messwerte geliefert.';
            } catch (Throwable $error) {
                if($error instanceof LuxtronikInstanceUnavailable) throw $error;
                $cache['error']=$error->getMessage();
                if($discover && $source===$this->WebEEVSourceKey()) {
                    $inventory['source']=$source;$inventory['nextAttempt']=time()+300;$inventory['error']=$cache['error'];
                    $this->SetBuffer('WebInventory',json_encode($inventory,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
                }
            }
            if (isset($client) && $source===$this->WebEEVSourceKey()) {
                $this->RememberWebInterfaceFormat($client->snapshot());
            }
            $cache['queriedAt']=microtime(true);
            $cache['nextAttempt']=microtime(true)+($cache['error']!==null?120:5);
            if ($source!==$this->WebEEVSourceKey()) return;
            $this->SetBuffer('WebEEVCache',json_encode($cache,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
            if ($cache['error']!==null) $this->SendDebug('WebSocket',$cache['error'],0);
            foreach ($cache['values'] as $ident=>$row) {
                $this->SendDebug('Datenquelle',$ident.': WebSocket ('.$row['webId'].') = '.json_encode($row['value']),0);
            }
            $this->PublishWebEEV();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function GetWebEEVPoint(string $ident): ?array
    {
        if (!$this->ReadPropertyBoolean('InstanceStatus')) return null;
        $cache=$this->WebEEVCache();
        $row=$cache['values'][$ident]??null;
        if ($row===null || time()-($cache['updatedAt']??0)>max(30,2*$this->ReadPropertyInteger('UpdateInterval')+5)) return null;
        return ['variableId'=>0,'ident'=>$ident,'value'=>$row['value'],'formatted'=>$row['formatted']??(number_format($row['value'],1,'.','').' %'),
            'unit'=>$row['unit']??'%','binary'=>is_bool($row['value']),'source'=>'WebSocket','webId'=>$row['webId']];
    }

    private function WebSocketStatusCaption(): string
    {
        $cache=$this->WebEEVCache();$inventory=$this->WebInventory();
        $known=!empty($inventory['discovery']['groups']) || !empty($cache['discovery']['groups']);
        if($known) return !empty($cache['error'])?'WebSocket unterstützt; aktuell fehlen Daten. Details unter Diagnose.':'WebSocket verfügbar – Informationsseiten werden automatisch eingebunden.';
        if(!empty($cache['error']) || !empty($inventory['error'])) return 'WebSocket-Erkennung fehlgeschlagen. Verbindung und Passwort prüfen; Details unter Diagnose.';
        return 'WebSocket wird beim Aktualisieren automatisch geprüft.';
    }

    private function PublishWebEEV(): void
    {
        $this->PublishMeasurements();
        $this->UpdateFormField('WebSocketStatus','caption',$this->WebSocketStatusCaption());
    }

    private function EnsureWebVariable(int $id,array $point,bool $setPosition=true): void
    {
        $native = isset($point['native']) ? self::DATA_POINT_CONFIG[$point['native']] : null;
        $name = $this->MeasurementLabel($id, $native['label'] ?? $point['label']);
        $this->RegisterLuxtronikVariable($native['type'] ?? $point['type'], $point['ident'], $name,
            $native['profile'] ?? $point['profile'] ?? 'WPLUX.EEV.Percent', $point['native'] ?? $id, digits: $native['decimals'] ?? 1);
        if($setPosition && isset(self::WEB_ONLY_POINTS[$id])) IPS_SetPosition($this->GetIDForIdent($point['ident']),$id);
    }

    private function SyncWebVariableSelection(): void
    {
        foreach ($this->MeasurementRows() as $row) {
            $point = self::WEB_ONLY_POINTS[(int)$row['id']] ?? null;
            if ($point !== null && ($row['enabled'] ?? null) === false) $this->DeleteVariableIfExists($point['ident']);
        }
    }

    public function GetWebEEVData(): string
    {
        $cache=$this->WebEEVCache();
        unset($cache['source']);
        $inventory=$this->WebInventory();unset($inventory['source']);
        $cache['inventory']=$inventory;
        return json_encode($cache,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
    }

    public function GetWebSocketData(): string
    {
        return $this->GetWebEEVData();
    }

    /** Explicit full server-side read, independent of the visualization and selected measurement objects. */
    public function RunWebSocketDiagnostic(): string
    {
        $report=['source'=>'WebSocket / Lux_WS','capturedAt'=>gmdate('c'),'ok'=>false];
        $lock='WPLUX.WebEEV.'.$this->InstanceID;
        $entered=false;
        try {
            if(!$this->ReadPropertyBoolean('InstanceStatus')) throw new RuntimeException('Die Instanz ist deaktiviert.');
            $entered=IPS_SemaphoreEnter($lock,1);
            if(!$entered) throw new RuntimeException('Eine WebSocket-Abfrage läuft bereits.');
            $source=$this->WebEEVSourceKey();
            $client=$this->NewWebEEVClient(5000);
            $eev=$client->read($this->ReadPropertyString('WebSocketPassword'));
            $snapshot=$client->snapshot();
            $this->RememberWebFirmware($snapshot);
            $this->MarkInterfaceSupported('websocket');
            $values=$eev+$this->MapWebSnapshot($snapshot);
            $report+=['navigation'=>$snapshot['navigation']??[],'count'=>$snapshot['count'],'groups'=>$snapshot['groups'],'errors'=>$snapshot['errors'],
                'mappedCount'=>count($values),'eev'=>$eev,'deviceTimezone'=>$this->ReadPropertyString('WebSocketTimezone')?:date_default_timezone_get()];
            $report['ok']=!empty($snapshot['complete']);
            if($source===$this->WebEEVSourceKey()) $this->SetBuffer('WebInventory',json_encode([
                'source'=>$source,'updatedAt'=>time(),'discovery'=>$snapshot,'mappedCount'=>count($values),
                'nextAttempt'=>time()+($report['ok']?86400:300)],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        } catch(Throwable $error) {
            if($error instanceof LuxtronikInstanceUnavailable) throw $error;
            $report['error']=$error->getMessage();
            if(isset($client)) $report['navigation']=$client->snapshot()['navigation']??[];
        } finally {
            if($entered) IPS_SemaphoreLeave($lock);
        }
        if (isset($client) && $source===$this->WebEEVSourceKey()) {
            $this->RememberWebInterfaceFormat($client->snapshot());
        }
        $this->UpdateFormField('WebInventoryStatus','caption',isset($report['count'])?'Bestandsabfrage am '.date('d.m.Y H:i:s').($report['ok']?' abgeschlossen.':' teilweise verfügbar; Details im Bericht.'):'Bestandsabfrage: '.($report['error']??'fehlgeschlagen'));
        return json_encode($report,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Current source, not protocol capability or an old object value. */
    private function CurrentPointSource(int $id, bool $published = true): string
    {
        if(!$this->ReadPropertyBoolean('InstanceStatus')) return 'Instanz deaktiviert';
        $reading=$published ? $this->MeasurementReading($id) : $this->InternalReading($id);
        if($reading!==null) return $reading['source']==='Modbus'?'Modbus/SHI':$reading['source'];
        // The complete Java frame can include unselected fields that are not retained in the live cache.
        $ident=$this->MeasurementIdent($id);
        if($ident!==null && $this->JavaHasMeasurement($ident)) return 'Java';
        return 'Keine aktuellen Daten';
    }

    private function AddWebEEVForm(array $form): array
    {
        $panel=['type'=>'ExpansionPanel','caption'=>'WebSocket-Ergänzung','items'=>[
            ['type'=>'Label','caption'=>'Ab Firmware 3.81, Port 8214 (Lux_WS). Fehlende benötigte Werte werden automatisch ergänzt, auch bei einem Java-Ausfall.'],
            ['type'=>'PasswordTextBox','name'=>'WebSocketPassword','caption'=>'Webinterface-Passwort'],
            ['type'=>'Label','caption'=>'Vollständige Bestandserfassung beim ersten Kontakt und täglich; im normalen Zyklus nur benötigte fehlende Werte. Zusatzvariablen werden nach Auswahl zyklisch gelesen.']
        ]];
        $cache=$this->WebEEVCache();
        $interval=$this->ReadPropertyInteger('UpdateInterval');
        $panel['items'][]=['type'=>'Label','caption'=>$interval>0?'Abfrage im normalen Aktualisierungszyklus (alle '.$interval.' Sekunden).':'Abfrage bei jeder manuellen Aktualisierung; der Aktualisierungstimer ist ausgeschaltet.'];
        $panel['items'][]=['type'=>'Label','caption'=>isset($cache['updatedAt'])?'Letzte WebSocket-Abfrage: '.date('d.m.Y H:i:s',$cache['updatedAt']):'Noch keine WebSocket-Abfrage durchgeführt.'];
        $inventory=$this->WebInventory();
        $panel['items'][]=['type'=>'Label','name'=>'WebInventoryStatus','caption'=>isset($inventory['updatedAt'])?'Letzte Bestandsabfrage: '.date('d.m.Y H:i:s',$inventory['updatedAt']).(empty($inventory['discovery']['complete'])?' (noch unvollständig)':''):'Die vollständige Bestandserfassung erfolgt beim ersten Kontakt und danach täglich.'];
        $panel['items'][]=['type'=>'ExpansionPanel','caption'=>'Diagnose','items'=>[
            ['type'=>'Button','caption'=>'Alle WebSocket-Werte prüfen und Bericht herunterladen','download'=>'luxtronik-websocket-diagnose.json',
                'onClick'=>'echo "data:application/json;base64," . base64_encode(WPLUX_RunWebSocketDiagnostic($id));'],
            ['type'=>'Label','caption'=>'Die Diagnose liest alle Informationsseiten mit den gespeicherten Zugangsdaten. Fehlerdatum und Zeitstempel verwenden standardmäßig die Symcon-Zeitzone.']]];
        if(!empty($cache['error'])) $panel['items'][]=['type'=>'Label','caption'=>'WebSocket: '.$cache['error']];
        $index=count($form['elements']);
        $saved=[];
        foreach(json_decode($this->ReadPropertyString('IDListe'),true)??[] as $row) $saved[(int)($row['id']??0)]=!empty($row['enabled']);
        foreach($form['elements'] as $i=>&$element) {
            if(($element['name']??'')!=='IDListe') continue;
            $index=$i;
            foreach($element['columns'] as &$column) if(($column['name']??'')==='interface') {
                $column['caption']='Verfügbar über';$column['width']='230px';
            }
            unset($column);
            $element['columns'][]=['name'=>'preferredSource','caption'=>'Bevorzugte Quelle','width'=>'180px','save'=>true,
                'edit'=>['type'=>'Select','options'=>[
                    ['caption'=>'Java (Standard)','value'=>'java'],
                    ['caption'=>'WebSocket','value'=>'websocket'],
                    ['caption'=>'Modbus/SHI','value'=>'modbus']]]];
            $element['columns'][]=['name'=>'source','caption'=>'Aktuelle Quelle','width'=>'160px','save'=>false];
            foreach($element['columns'] as &$column) if(isset($column['width']) && ctype_digit((string)$column['width'])) $column['width'].='px';
            unset($column);
            $definitions=$this->WebDefinitions();
            foreach($element['values'] as &$row) if(isset($definitions[(int)$row['id']])) $row['interface'].=' + WebSocket';
            unset($row);
            foreach(self::WEB_ONLY_POINTS as $id=>$point) if(empty($point['aliasOf']) || !empty($saved[$id])) $element['values'][]=[
                'enabled'=>$saved[$id]??false,'id'=>$id,'name'=>$point['label'],'interface'=>'WebSocket'];
            foreach($element['values'] as &$row) {
                $row['preferredSource']=$this->MeasurementSourceOrder((int)$row['id'])[0]??$this->ReadPropertyString('MeasurementBulkSource');
                $row['source']=$this->CurrentPointSource((int)$row['id'], !empty($row['enabled']));
            }
            unset($row);
        }
        unset($element);
        $bulk=['type'=>'RowLayout','items'=>[
            ['type'=>'Select','name'=>'MeasurementBulkSource','caption'=>'Lesequelle gesammelt auswählen',
                'options'=>[['caption'=>'Java','value'=>'java'],['caption'=>'WebSocket','value'=>'websocket'],['caption'=>'Modbus/SHI','value'=>'modbus']]],
            ['type'=>'Button','caption'=>'Für alle passenden Messwerte übernehmen',
                'onClick'=>'WPLUX_ApplyMeasurementSource($id, $MeasurementBulkSource, is_string($IDListe) ? $IDListe : json_encode($IDListe));']
        ]];
        array_splice($form['elements'],$index,0,[$panel,$bulk,['type'=>'Label','name'=>'MeasurementBulkResult','caption'=>'']]);
        return $form;
    }
}
