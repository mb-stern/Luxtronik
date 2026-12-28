"""Exercise the actual PHP action against a loopback Lux_WS peer. Run python tests/display.py."""
import base64
import hashlib
import json
import os
from contextlib import contextmanager
from pathlib import Path
import socketserver
import struct
import subprocess
import threading
import uuid

here = Path(__file__).resolve().parent
bitmap = base64.b64encode(bytes([1] + [0] * 1278 + [128])).decode()


class Peer(socketserver.StreamRequestHandler):
    def handle(self):
        self.connection.settimeout(3)
        headers = {}
        for line in self.rfile:
            if line == b'\r\n':
                break
            if b':' in line:
                name, value = line.decode().strip().split(':', 1)
                headers[name.lower()] = value.strip()
        key = headers['sec-websocket-key'] + '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'
        accept = base64.b64encode(hashlib.sha1(key.encode()).digest()).decode()
        self.wfile.write(('HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n'
                           f'Sec-WebSocket-Accept: {accept}\r\nSec-WebSocket-Protocol: Lux_WS\r\n\r\n').encode())
        def send(text):
            data = text.encode()
            self.wfile.write(b'\x81\x7e' + struct.pack('!H', len(data)) + data if len(data)>=126 else bytes([129,len(data)]) + data)
        mode = self.server.mode
        position = 0
        opened = False
        menu = 'remote-' + str(len(self.server.commands))
        while True:
            head = self.rfile.read(2)
            if not head:
                return
            assert head[0] == 129 and head[1] & 128
            size = head[1] & 127
            if size == 126:
                size = int.from_bytes(self.rfile.read(2), 'big')
            mask = self.rfile.read(4)
            command = bytes(v ^ mask[i%4] for i,v in enumerate(self.rfile.read(size))).decode()
            self.server.commands.append(command)
            if command.startswith('MOVE;'):
                assert opened
                position += {'MOVE;0':1,'MOVE;1':-1}.get(command,0)
                if mode == 'push':
                    send(f'<Values><item id="lcd"><value>{bitmap}</value></item></Values>')
                    send('<Values/>')
            if command == 'REFRESH':
                if opened:
                    if self.server.mode=='busy':
                        return
                    if self.server.mode=='locked':
                        send('<Values><readOnly>1</readOnly></Values>')
                        continue
                    frame = base64.b64encode(bytes([1,position%256]+[0]*1277+[128])).decode()
                    if mode.startswith('json'):
                        send(json.dumps(dict(type='values',items=[dict(id='0xc540b8',value=frame)])))
                    else:
                        send(f'<Values><item id="lcd"><value><img>{frame}</img></value></item></Values>')
                    continue
                if mode == 'read':
                    send('<Navigation><item><name>Informationen</name><item><name>Ausgänge</name>'
                         '<item id="h"><name>EEV Heizen</name><value>34.8 %</value></item>'
                         '</item></item></Navigation>')
                    continue
                if mode == 'silent':
                    continue
                if mode.startswith('json'):
                    nav = json.loads((here/'fixtures/websocket-json-navigation.json').read_text())
                    nav['items'][-1]['readOnly'] = mode == 'json_locked'
                    send(json.dumps(nav))
                elif mode == 'missing':
                    send('<Navigation/>')
                else:
                    lock = '<readOnly>1</readOnly>' if mode=='locked' else ''
                    other = '<item id="old"><name>Fernsteuerung</name></item>' if mode=='alternate' else ''
                    send(f'<Navigation>{other}<ITEM id="{menu}"><NAME>Remote Display</NAME>{lock}</ITEM></Navigation>')
            elif command == 'GET;old':
                send('<Content/>')
            elif command == 'GET;0xc5b080':
                opened = True
                data = json.loads((here/'fixtures/websocket-json-content.json').read_text())
                data['remote'] = bitmap
                send(json.dumps(data))
            elif command == 'GET;'+menu:
                if mode == 'relocked':
                    send('<Navigation><item id="remote"><name>Fernsteuerung</name><readOnly>1</readOnly></item></Navigation>')
                    continue
                opened = True
                image = 'bad' if mode=='bad' else bitmap
                send(f'<Content><ITEM id="lcd"><value><IMG>{image}</IMG></value></ITEM></Content>')


@contextmanager
def simulator():
    with socketserver.TCPServer(('127.0.0.1',0), Peer) as server:
        server.commands = []
        thread = threading.Thread(target=server.serve_forever,daemon=True)
        thread.start()
        try:
            yield server
        finally:
            server.shutdown()
            thread.join()


def call(server, action, mode='xml', raw=None):
    server.mode = mode
    server.commands = []
    request = raw or json.dumps(dict(id=uuid.uuid4().hex, session=uuid.uuid4().hex, action=action))
    result = subprocess.run(['php',str(here/'display-driver.php'),str(server.server_address[1]),mode],
                            input=request, capture_output=True, text=True, timeout=6, check=True).stdout
    assert 'test-only-123' not in result and 'LOGIN;' not in result
    if mode in ('read','push'):
        return json.loads(result)
    if mode == 'tile':
        return result
    replies = json.loads(result)
    if replies:
        assert len(replies)==1 and replies[0]['id']==json.loads(request)['id']
        assert replies[0]['type']=='controllerDisplay'
        return replies[0]
    return None


class Dialog:
    def __init__(self,server):
        self.server = server
        self.worker = None
        self.session = uuid.uuid4().hex

    def request(self,action,raw=None):
        if action=='open':
            self.close()
            self.worker=subprocess.Popen(['php',str(here/'display-driver.php'),str(self.server.server_address[1]),'stream'],
                                         stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True)
        if action=='close':
            self.close()
            return None
        data = raw or json.dumps(dict(id=uuid.uuid4().hex,session=self.session,action=action))
        self.worker.stdin.write(data+'\n')
        self.worker.stdin.flush()
        result=self.worker.stdout.readline()
        assert result and 'test-only-123' not in result and 'LOGIN;' not in result
        reply=json.loads(result)
        assert reply['id']==json.loads(data)['id']
        if 'error' in reply:
            self.worker.wait(timeout=4)
            self.worker=None
        return reply

    def close(self):
        if self.worker:
            self.worker.stdin.close()
            self.worker.wait(timeout=4)
            self.worker=None


if __name__ == '__main__':
    with simulator() as server:
        assert call(server,'screen','read')['EEV_Heizen']['value']==34.8
        assert server.commands==['LOGIN;test-only-123','REFRESH']
        print('PASS ordinary WebSocket measurement with shared login')
        for mode in ['xml','json','alternate']:
            reply = call(server,'open',mode)
            assert reply['image']==bitmap and reply['format']==('json' if mode=='json' else 'xml')
            assert server.commands[:2]==['LOGIN;test-only-123','REFRESH']
            assert not any(c.startswith('MOVE;') for c in server.commands)
        print('PASS XML, nested bitmap, menu fallback and captured JSON navigation')
        assert call(server,'open','push') == [dict(image=bitmap,format='xml'),dict(heartbeat=True)]
        assert server.commands[-1]=='MOVE;0' and server.commands.count('REFRESH')==1
        print('PASS pushed LCD and empty delta without extra REFRESH or stale redraw')
        for mode in ['xml','json']:
            server.commands=[]
            server.mode=mode
            dialog=Dialog(server)
            for key,position in [('open',0),('right',1),('screen',1),('right',2),('screen',2),('screen',2),('right',3),('screen',3),('left',2),('screen',2),('press',2),('release',2),('press',2),('release',2)]:
                reply=dialog.request(key)
                if key == 'open':
                    stream_id = reply['id']
                elif key != 'screen':
                    assert reply['sent'] and 'image' not in reply
                    continue
                if key == 'screen':
                    assert reply['streamID'] == stream_id
                assert base64.b64decode(reply['image'])[1]==position,(mode,key,position)
            dialog.close()
            assert server.commands.count('LOGIN;test-only-123')==1
            assert sum(c.startswith('GET;') for c in server.commands)==1
            assert [c for c in server.commands if c.startswith('MOVE;')]==['MOVE;0']*3+['MOVE;1','MOVE;2','MOVE;6','MOVE;2','MOVE;6']
        assert call(server,'left')['error']=='connection' and not server.commands
        print('PASS XML/JSON cursor 0-1-2-2-3-2, single login, Enter release and orphan key rejected')
        for mode in ['locked','json_locked','bad','missing','disabled','busy','silent','relocked']:
            assert call(server,'open',mode)['error']==dict(json_locked='locked',bad='image',silent='connection',relocked='connection').get(mode,mode)
            assert not any(c.startswith('MOVE;') for c in server.commands)
            if mode in ('disabled','busy'):
                assert not server.commands
        for raw in ['{','[]',json.dumps(dict(id='a'*32,action='MOVE;2')),json.dumps(dict(id='a'*32,action='left',host='invalid'))]:
            assert call(server,'left',raw=raw) is None and not server.commands
        print('PASS lock, timeout, missing menu, invalid frame, busy, inactive and forged requests')

def check_browser(browser, html):
    """Bridge the HTML SDK to PHP without exposing a network endpoint."""
    with simulator() as server:
        for width, mode in [(1200,'xml'),(390,'json')]:
            page = browser.new_page(viewport={'width':width,'height':850})
            page.set_default_timeout(4500)
            calls, errors, sockets = [], [], []
            page.on('pageerror',lambda e:errors.append(str(e)))
            page.on('websocket',lambda w:sockets.append(w.url))
            dialog=Dialog(server)
            def action(ident, value):
                assert ident == 'ControllerDisplay'
                request = json.loads(value)
                assert set(request)=={'action','id','session'}
                calls.append(request['action'])
                server.mode=mode
                return dialog.request(request['action'],raw=value)
            page.expose_function('relay',action)
            page.add_init_script("""window.requestAction=async (name,value)=>{
                const reply=await window.relay(name,value);
                if (!reply) return;
                if (reply.streamID) {
                    window.handleMessage({type:'controllerDisplay',id:reply.id,sent:true});
                    reply.id=reply.streamID;
                }
                window.handleMessage(reply);
            }""")
            page.route('https://symcon.test/**',lambda r:r.fulfill(content_type='text/html',
                body=html if r.request.url.endswith('.html') else ''))
            page.goto('https://symcon.test/test.html')
            page.evaluate('window.handleMessage({type:"update",config:{luxtronikWebInterfaceURL:"http://127.0.0.1/",luxtronikWebInterfacePaths:{xml:"/Webserver/index.html",json:"/"}}})')
            assert not calls
            assert not errors, errors
            page.locator('#gSettings').dispatch_event('click')
            assert not errors, errors
            ready = '#wp-luxtronik-controls:not([disabled])'
            page.wait_for_selector(ready)
            assert page.locator('#wp-luxtronik-password').count()==0
            assert page.locator('#wp-luxtronik-external').get_attribute('href')=='http://127.0.0.1/'+('Webserver/index.html' if mode=='xml' else '')
            lcd = page.locator('#wp-luxtronik-display')
            assert lcd.evaluate('e=>Array.from(e.getContext("2d").getImageData(0,0,1,1).data)')==[255,255,255,255]
            assert lcd.evaluate('e=>e.getContext("2d").getImageData(159,63,1,1).data[0]')==255
            cursor = '''position=>{
                const ctx=document.querySelector('#wp-luxtronik-display').getContext('2d');
                return Array.from({length:8},(_,i)=>ctx.getImageData(1,i,1,1).data[0])
                    .reduce((n,p,i)=>n+(p?1<<i:0),0)===position;
            }'''
            page.evaluate('''()=>{const b=document.querySelector('[data-luxtronik-turn="0"]');
                b.click(); b.click(); b.click();}''')
            page.wait_for_function(cursor,arg=3)
            lcd.press('ArrowLeft')
            page.wait_for_function(cursor,arg=2)
            page.locator('#wp-luxtronik-press').click()
            page.wait_for_timeout(1100)
            assert page.evaluate(cursor,2)
            expected=['right']*3+['left','release','press','release']
            assert [x for x in calls if x not in ('screen','open','close')]==expected,calls
            original = mode
            mode='busy'
            lcd.press('ArrowLeft')
            page.wait_for_function('document.querySelector("#wp-luxtronik-help").textContent.includes("Wiederverbindung")')
            mode=original
            page.wait_for_selector(ready)
            assert [x for x in calls if x not in ('screen','open','close')]==expected+['left','release'],calls
            assert calls[-1]=='open'
            mode='locked'
            page.wait_for_function('document.querySelector("#wp-luxtronik-help").textContent.includes("nicht zur Bedienung")')
            assert page.locator('#wp-luxtronik-controls').evaluate('e=>e.disabled')
            page.locator('#wp-luxtronik-close').click()
            page.wait_for_timeout(100)
            count=len(calls)
            page.evaluate('window.handleMessage({type:"controllerDisplay",id:"stale",image:"bad"})')
            page.wait_for_timeout(1700)
            assert len(calls)==count and not sockets and not errors,(calls,sockets,errors)
            page.close()
            print('PASS HTTPS tile, PHP relay, LCD, keys, reconnect, lock and close',width)


if __name__=='__main__' and os.getenv('WP_DISPLAY_BROWSER'):
    from playwright.sync_api import sync_playwright
    with socketserver.TCPServer(('127.0.0.1',0), Peer) as server:
        html=call(server,'screen','tile')
        assert 'wp-luxtronik-display' in html and 'new WebSocket(' not in html
    with sync_playwright() as p:
        browser=p.chromium.launch(executable_path=os.environ['WP_DISPLAY_BROWSER'],headless=True)
        check_browser(browser,html)
        browser.close()
